<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\CatalogVersion;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/*
 * FT-PROD-02 (docs/06 §4, CAP-11, BR-19, BR-32, R6): quick registration, commit C-16, in its modes new, attach
 * and price, with the permissions and the products.quick_register approval; BARCODE_TAKEN; the pack barcode
 * that adds the pack factor; and the opening count of a Kasir-screen registration, which keeps the sale that
 * follows inside the stock and the ledger complete. The one-line correction (C-10) is tested in
 * FT-INV-02 (tests/Feature/StockCorrectionTest.php).
 */

beforeEach(function () {
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'allow_negative_stock' => false]);
    $this->admin = qrPin(userWithRole('admin', [$this->outlet], ['name' => 'Andi Admin']));
    $this->owner = qrPin(userWithRole('owner', [], ['name' => 'Bu Owner']));
    $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Sari Kasir']);
    $this->pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->meter = Unit::query()->where('code', 'm')->value('id');
    $this->pulpen = Product::factory()->create(['code' => 'P000003', 'name' => 'Pulpen gel', 'unit_id' => $this->pcs, 'price' => 4500]);
    $this->lakban = Product::factory()->create(['code' => 'P000011', 'name' => 'Lakban bening', 'unit_id' => $this->pcs, 'price' => 0]);
    DB::table('product_barcodes')->insert(['product_id' => $this->pulpen->id, 'code' => '8991234500031', 'created_by' => $this->admin->id]);
    $this->dus = DB::table('product_packs')->insertGetId(['product_id' => $this->pulpen->id, 'name' => 'Dus', 'factor_milli' => 12_000, 'created_at' => now(), 'updated_at' => now()]);
});

function qrPin(User $user, string $pin = '482916'): User
{
    $user->forceFill(['pin_hash' => Hash::make($pin)])->save();

    return $user->fresh();
}

/** A quick-store request; context pos unless the test says otherwise. */
function qrPost(User $user, array $body = [], ?string $key = null)
{
    return test()->actingAs($user)->postJson('/products/quick', $body + ['client_uuid' => $key ?? (string) Str::uuid(), 'context' => 'pos']);
}

function qrNew(array $extra = []): array
{
    return $extra + ['mode' => 'new', 'code' => '8991234599990', 'name' => 'Penggaris 30 cm', 'unit_id' => Unit::query()->where('code', 'pcs')->value('id'), 'price' => 4000, 'opening_qty_milli' => 5000];
}

/** The binds a products.quick_register approval carries for a request body: what that mode stores, null for the rest. */
function qrBinds(array $body): array
{
    $none = ['product_id' => null, 'pack_id' => null, 'name' => null, 'unit_id' => null, 'price' => null, 'opening_qty_milli' => null];

    return ['mode' => $body['mode'], 'code' => $body['code']] + match ($body['mode']) {
        'new' => ['name' => $body['name'], 'unit_id' => $body['unit_id'], 'price' => $body['price'] ?? null, 'opening_qty_milli' => $body['opening_qty_milli'] ?? null] + $none,
        'attach' => ['product_id' => $body['product_id'], 'pack_id' => $body['pack_id'] ?? null] + $none,
        'price' => ['product_id' => $body['product_id'], 'price' => $body['price']] + $none,
    };
}

function qrToken(User $requester, User $approver, array $binds): string
{
    return test()->actingAs($requester)->postJson('/approvals', [
        'client_uuid' => (string) Str::uuid(), 'action' => 'products.quick_register', 'binds' => $binds, 'approver_id' => $approver->id, 'pin' => '482916',
    ])->assertOk()->json('token');
}

function qrBalance(int $productId): ?object
{
    return DB::table('stock_balances')->where('product_id', $productId)->first();
}

describe('FT-PROD-02', function () {
    it('registers from Terima without a price: unsellable until priced, listed for pricing, no opening count', function () {
        $version = CatalogVersion::current();
        $r = qrPost($this->admin, qrNew(['context' => 'receive', 'price' => null, 'opening_qty_milli' => null, 'code' => '8991234500086']))
            ->assertOk()->assertJson(['mode' => 'new', 'price' => 0, 'number' => null, 'replayed' => false, 'barcode' => '8991234500086']);

        $product = Product::query()->findOrFail($r->json('product_id'));
        expect($product->code)->toMatch('/^P\d{6}$/')->and($product->price)->toBe(0)->and($product->canBeSold())->toBeFalse()
            ->and($product->track_stock)->toBeTrue()->and($product->is_sellable)->toBeTrue()
            ->and(DB::table('product_barcodes')->where('code', '8991234500086')->value('product_id'))->toBe($product->id)
            ->and(DB::table('stock_documents')->count())->toBe(0)
            ->and(qrBalance($product->id)->qty_milli)->toBe(0)
            ->and(CatalogVersion::current())->toBe($version + 1);
        expect(auditEvents('product.created'))->toHaveCount(1)
            ->and(auditEvents('product.quick_registered')->sole()->data)->toMatchArray(['mode' => 'new', 'context' => 'receive'])
            ->and(auditEvents('product.price_changed'))->toHaveCount(0);

        // It waits for a price on the product list that Beranda links to (R6).
        $list = $this->getJson('/products?noprice=1&sellable=1')->assertOk()->json('data');
        expect(collect($list)->pluck('code'))->toContain($product->code, 'P000011');
        // It is not for sale until priced: the catalog carries it with price 0 (IS-12).
        expect(collect($this->getJson('/catalog')->json('products'))->firstWhere('id', $product->id))->price->toBe(0);
    });

    it('takes an optional price from Terima and Hitung and audits it as a price change', function () {
        $r = qrPost($this->admin, qrNew(['context' => 'count', 'price' => 2500, 'opening_qty_milli' => null]))->assertOk()->assertJson(['price' => 2500, 'number' => null]);
        $product = Product::query()->findOrFail($r->json('product_id'));
        expect($product->price)->toBe(2500)->and($product->canBeSold())->toBeTrue()
            ->and(auditEvents('product.price_changed')->sole()->data)->toMatchArray(['old' => 0, 'new' => 2500])
            ->and(DB::table('stock_documents')->count())->toBe(0);
        // Terima and Hitung have no opening count, and only Terima, Hitung and Kasir screens exist.
        qrPost($this->admin, qrNew(['context' => 'receive', 'code' => '8991234599991', 'opening_qty_milli' => 3000]))
            ->assertStatus(422)->assertJsonPath('error.fields.opening_qty_milli', ['Jumlah awal hanya dari layar Kasir.']);
        qrPost($this->admin, qrNew(['context' => 'stok']))->assertStatus(422);
    });

    it('posts one opening count with the Kasir-screen registration, so the sale that follows stays inside the stock', function () {
        $r = qrPost($this->admin, qrNew())->assertOk()->assertJson(['price' => 4000]);
        $product = Product::query()->findOrFail($r->json('product_id'));
        $number = $r->json('number');
        expect($number)->toMatch('/^SO-LTS1-\d{6}-0001$/');

        $doc = DB::table('stock_documents')->where('number', $number)->sole();
        $line = DB::table('stock_count_lines')->where('stock_document_id', $doc->id)->sole();
        expect($doc)->type->toBe('SO')->status->toBe('POSTED')->source->toBe('quick_register')->posted_by->toBe($this->admin->id)
            ->and($line)->product_id->toBe($product->id)->system_qty_milli->toBe(0)->counted_qty_milli->toBe(5000)->delta_qty_milli->toBe(5000)
            ->and(DB::table('stock_movements')->where('product_id', $product->id)->sole())
            ->type->toBe('COUNT')->qty_milli->toBe(5000)->qty_after_milli->toBe(5000)->document_number->toBe($number)->source_id->toBe((int) $line->id)
            ->and(qrBalance($product->id))->qty_milli->toBe(5000)
            ->and(auditEvents('stock_count.posted')->sole()->data)->toMatchArray(['number' => $number, 'source' => 'quick_register', 'counted_qty_milli' => 5000]);

        // The document is in Riwayat dokumen and its detail lists the opening line (system 0, counted 5, delta +5).
        expect(collect($this->getJson('/stock/documents?type=SO')->json('data'))->pluck('number'))->toContain($number);
        $this->get("/stock/documents/$number")->assertOk();

        // Selling 2 leaves quantity − sold; selling past the rest stays blocked (BR-14, INV-11).
        $this->actingAs($this->kasir)->post('/shifts', ['opening_float' => 100000, 'client_uuid' => (string) Str::uuid()])->assertRedirect('/pos');
        $cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
        $sell = fn (int $qty) => $this->postJson('/pos/checkout', [
            'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $product->id, 'qty_milli' => $qty, 'expected_price' => 4000]],
            'payments' => [['payment_method_id' => $cash, 'tendered' => 100000]],
        ]);
        $sell(2000)->assertOk();
        expect(qrBalance($product->id)->qty_milli)->toBe(3000);
        $sell(4000)->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
        expect(qrBalance($product->id)->qty_milli)->toBe(3000);
        $sell(3000)->assertOk();
        expect(qrBalance($product->id)->qty_milli)->toBe(0)->and(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('requires the price and Jumlah di toko sekarang on the Kasir screen and writes nothing when a rule fails', function () {
        qrPost($this->admin, qrNew(['price' => null]))->assertStatus(422)->assertJsonPath('error.fields.price', ['Harga jual wajib diisi.']);
        qrPost($this->admin, qrNew(['opening_qty_milli' => null]))->assertStatus(422)->assertJsonPath('error.fields.opening_qty_milli', ['Jumlah di toko minimal 1.']);
        qrPost($this->admin, qrNew(['opening_qty_milli' => 500]))->assertStatus(422)->assertJsonPath('error.fields.opening_qty_milli', ['Jumlah di toko minimal 1.']);
        qrPost($this->admin, qrNew(['opening_qty_milli' => 1500]))->assertStatus(422)->assertJsonPath('error.fields.opening_qty_milli', ['Jumlah tidak valid.']);
        qrPost($this->admin, qrNew(['name' => '  ']))->assertStatus(422)->assertJsonPath('error.fields.name', ['Nama produk wajib diisi.']);
        qrPost($this->admin, qrNew(['code' => ' 899 ']))->assertOk(); // trimmed as scanned (BR-19)
        qrPost($this->admin, qrNew(['code' => 'a b', 'unit_id' => $this->meter, 'opening_qty_milli' => 1500]))->assertOk(); // decimals for a decimal unit
        qrPost($this->admin, qrNew(['code' => str_repeat('9', 65)]))->assertStatus(422)->assertJsonPath('error.fields.code', ['Kode terlalu panjang (maks. 64 karakter).']);

        expect(Product::query()->count())->toBe(2 + 2)->and(DB::table('stock_documents')->count())->toBe(2)
            ->and(DB::table('product_barcodes')->where('code', '899')->exists())->toBeTrue()
            ->and(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('replays a repeated key without a second product or opening count and refuses the key for other data', function () {
        $key = (string) Str::uuid();
        $first = qrPost($this->admin, qrNew(), $key)->assertOk()->assertJson(['replayed' => false]);
        qrPost($this->admin, qrNew(), $key)->assertOk()->assertJson(['replayed' => true, 'product_id' => $first->json('product_id'), 'number' => $first->json('number')]);
        qrPost($this->admin, qrNew(['name' => 'Lain']), $key)->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        qrPost($this->owner, qrNew(), $key)->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');
        expect(Product::query()->where('name', 'Penggaris 30 cm')->count())->toBe(1)->and(DB::table('stock_documents')->count())->toBe(1)
            ->and(DB::table('stock_movements')->count())->toBe(1);
    });

    it('refuses a taken barcode with BARCODE_TAKEN naming the product, across barcodes, packs and product codes', function () {
        DB::table('product_barcodes')->insert(['product_id' => $this->pulpen->id, 'pack_id' => $this->dus, 'code' => '8991234500123', 'created_by' => $this->admin->id]);
        $taken = fn (string $code, array $extra = []) => qrPost($this->admin, qrNew(['code' => $code] + $extra))
            ->assertStatus(422)->assertJsonPath('error.code', 'BARCODE_TAKEN')->assertJsonPath('error.message', 'Barcode sudah dipakai oleh Pulpen gel.')
            ->assertJsonPath('error.details.product_id', $this->pulpen->id);
        $taken('8991234500031');
        $taken('8991234500123'); // a pack's barcode
        $taken('p000003'); // another product's code, case-insensitive (BR-19)
        qrPost($this->admin, ['mode' => 'attach', 'code' => '8991234500031', 'product_id' => $this->lakban->id])
            ->assertStatus(422)->assertJsonPath('error.code', 'BARCODE_TAKEN');
        expect(Product::query()->count())->toBe(2)->and(DB::table('document_sequences')->count())->toBe(0);

        // Barcodes are exact: leading zeros and case matter, so these are free.
        qrPost($this->admin, qrNew(['code' => '08991234500031']))->assertOk();
        qrPost($this->admin, qrNew(['code' => 'ab-1']))->assertOk();
        qrPost($this->admin, qrNew(['code' => 'AB-1']))->assertOk();
    });

    it('attaches a barcode to an existing product, or to one of its packs so a scan adds the pack factor', function () {
        $version = $this->lakban->fresh()->version;
        $a = qrPost($this->admin, ['mode' => 'attach', 'code' => '8991234500086', 'product_id' => $this->lakban->id, 'context' => 'receive'])
            ->assertOk()->assertJson(['mode' => 'attach', 'product_id' => $this->lakban->id, 'barcode' => '8991234500086', 'pack_id' => null, 'number' => null]);
        qrPost($this->admin, ['mode' => 'attach', 'code' => '8991234500147', 'product_id' => $this->pulpen->id, 'pack_id' => $this->dus])
            ->assertOk()->assertJson(['pack_id' => $this->dus]);

        expect(DB::table('product_barcodes')->where('code', '8991234500086')->first())->product_id->toBe($this->lakban->id)->pack_id->toBeNull()
            ->and(DB::table('product_barcodes')->where('code', '8991234500147')->first())->product_id->toBe($this->pulpen->id)->pack_id->toBe($this->dus)
            ->and(auditEvents('product.barcode_added'))->toHaveCount(2)
            ->and(auditEvents('product.quick_registered'))->toHaveCount(2)
            ->and(DB::table('stock_documents')->count())->toBe(0);
        // The catalog hands the pack barcode out with its pack, and the lookup says which pack matched.
        $pen = collect($this->getJson('/catalog')->json('products'))->firstWhere('id', $this->pulpen->id);
        expect(collect($pen['barcodes'])->firstWhere('code', '8991234500147'))->packId->toBe($this->dus)
            ->and(collect($pen['packs'])->firstWhere('id', $this->dus))->factorMilli->toBe(12_000);
        $this->getJson('/catalog/lookup?code=8991234500147')->assertOk()->assertJson(['packId' => $this->dus, 'match' => 'barcode']);

        // A form loaded before the change refuses to save over it (the attach raised the version).
        expect(Product::query()->find($this->lakban->id)->version)->toBe($version + 1);
        $this->putJson("/products/{$this->lakban->id}", productPayload(['name' => 'Lakban bening', 'code' => 'P000011', 'price' => 0, 'client_uuid' => null]) + ['version' => $version])
            ->assertStatus(409)->assertJsonPath('error.code', 'STALE_VERSION');
    });

    it('refuses to attach to a missing, inactive or foreign-pack target', function () {
        $other = Product::factory()->create(['name' => 'Spidol']);
        $foreignPack = DB::table('product_packs')->insertGetId(['product_id' => $other->id, 'name' => 'Pak', 'factor_milli' => 6000, 'created_at' => now(), 'updated_at' => now()]);
        qrPost($this->admin, ['mode' => 'attach', 'code' => '8990000000001', 'product_id' => 999_999])->assertStatus(422)->assertJsonPath('error.fields.product_id', ['Produk tidak ditemukan.']);
        qrPost($this->admin, ['mode' => 'attach', 'code' => '8990000000001'])->assertStatus(422)->assertJsonPath('error.fields.product_id', ['Pilih produk.']);
        qrPost($this->admin, ['mode' => 'attach', 'code' => '8990000000001', 'product_id' => $this->pulpen->id, 'pack_id' => $foreignPack])
            ->assertStatus(422)->assertJsonPath('error.fields.pack_id', ['Kemasan tidak valid.']);
        $this->pulpen->forceFill(['is_active' => false])->save();
        qrPost($this->admin, ['mode' => 'attach', 'code' => '8990000000001', 'product_id' => $this->pulpen->id])
            ->assertStatus(422)->assertJsonPath('error.fields.product_id', ['Pulpen gel nonaktif.']);
        expect(DB::table('product_barcodes')->where('code', '8990000000001')->exists())->toBeFalse();
    });

    it('fills a missing price once and never overwrites a price someone set meanwhile', function () {
        $body = ['mode' => 'price', 'code' => 'P000011', 'product_id' => $this->lakban->id, 'price' => 8500];
        $before = $this->lakban->fresh()->version;
        qrPost($this->admin, $body)->assertOk()->assertJson(['mode' => 'price', 'price' => 8500, 'barcode' => null]);
        expect($this->lakban->fresh())->price->toBe(8500)->version->toBe($before + 1)
            ->and(auditEvents('product.price_changed')->sole()->data)->toMatchArray(['old' => 0, 'new' => 8500])
            ->and(auditEvents('product.quick_registered')->sole()->data)->toMatchArray(['mode' => 'price']);
        qrPost($this->admin, ['price' => 9000] + $body)->assertStatus(422)->assertJsonPath('error.fields.price', ['Lakban bening sudah punya harga jual.']);
        qrPost($this->admin, ['price' => 0] + $body)->assertStatus(422);
        qrPost($this->admin, ['context' => 'receive'] + ['price' => 100] + $body)->assertStatus(422)->assertJsonPath('error.fields.mode', ['Isi harga hanya dari layar Kasir.']);
        expect($this->lakban->fresh()->price)->toBe(8500);

        $this->lakban->forceFill(['price' => 0, 'is_sellable' => false])->save();
        qrPost($this->admin, $body)->assertStatus(422)->assertJsonPath('error.fields.product_id', ['Lakban bening bukan barang jual.']);
    });

    it('asks a Kasir for an approval and spends the token once, bound to mode, code and product', function () {
        // Without a token: APPROVAL_REQUIRED with the approvers of the outlet, nothing written.
        qrPost($this->kasir, qrNew())->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_REQUIRED')
            ->assertJsonPath('error.details.action', 'products.quick_register')
            ->assertJsonCount(2, 'error.details.approvers');
        expect(Product::query()->count())->toBe(2);

        $token = qrToken($this->kasir, $this->admin, qrBinds(qrNew()));
        // A token for another code, another mode or another requester is refused, and stays unspent.
        qrPost($this->kasir, qrNew(['code' => '8991234599991', 'approval_token' => $token]))->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        qrPost($this->kasir, ['mode' => 'attach', 'code' => '8991234599990', 'product_id' => $this->lakban->id, 'approval_token' => $token])->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        expect(Product::query()->count())->toBe(2);

        $key = (string) Str::uuid();
        $r = qrPost($this->kasir, qrNew(['approval_token' => $token]), $key)->assertOk()->assertJson(['price' => 4000]);
        $product = Product::query()->findOrFail($r->json('product_id'));
        // R6: the price is accepted under the approval, and both the product and its opening count name the approver.
        expect($product->price)->toBe(4000)->and(qrBalance($product->id)->qty_milli)->toBe(5000)
            ->and(auditEvents('product.quick_registered')->sole())->approver_id->toBe($this->admin->id)->user_id->toBe($this->kasir->id)
            ->and(auditEvents('stock_count.posted')->sole())->approver_id->toBe($this->admin->id)
            ->and(DB::table('stock_documents')->value('posted_by'))->toBe($this->kasir->id)
            ->and(DB::table('approvals')->whereNull('used_at')->count())->toBe(0);
        // The same key replays without a token; a new key with the spent token is refused.
        qrPost($this->kasir, qrNew(), $key)->assertOk()->assertJson(['replayed' => true, 'product_id' => $product->id]);
        qrPost($this->kasir, qrNew(['code' => '8991234599991', 'approval_token' => $token]))->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        expect(Product::query()->count())->toBe(3);
    });

    it('backs only the price, quantity, name, unit and pack that were approved (GAP-010)', function () {
        $token = qrToken($this->kasir, $this->admin, qrBinds(qrNew(['price' => 10000, 'opening_qty_milli' => 1000])));
        foreach ([
            ['price' => 100, 'opening_qty_milli' => 1000],
            ['price' => 10000, 'opening_qty_milli' => 9000],
            ['price' => 10000, 'opening_qty_milli' => 1000, 'name' => 'Penggaris 50 cm'],
            ['price' => 10000, 'opening_qty_milli' => 1000, 'unit_id' => Unit::query()->where('code', '!=', 'pcs')->value('id')],
        ] as $change) {
            qrPost($this->kasir, qrNew($change + ['approval_token' => $token]))->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        }
        expect(Product::query()->count())->toBe(2)->and(DB::table('approvals')->whereNull('used_at')->count())->toBe(1);
        qrPost($this->kasir, qrNew(['price' => 10000, 'opening_qty_milli' => 1000, 'approval_token' => $token]))->assertOk()->assertJson(['price' => 10000]);

        // Isi harga: another price is another approval.
        $this->lakban->forceFill(['price' => 0])->save();
        $price = ['mode' => 'price', 'code' => 'P000011', 'product_id' => $this->lakban->id, 'price' => 7000];
        $priceToken = qrToken($this->kasir, $this->admin, qrBinds($price));
        qrPost($this->kasir, ['price' => 70] + $price + ['approval_token' => $priceToken])->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_INVALID');
        expect($this->lakban->fresh()->price)->toBe(0);
        qrPost($this->kasir, $price + ['approval_token' => $priceToken])->assertOk();
    });

    it('lets a Kasir attach a barcode or fill a price only with an approval, and never from Terima or Hitung', function () {
        $attach = ['mode' => 'attach', 'code' => '8991234500086', 'product_id' => $this->lakban->id];
        qrPost($this->kasir, $attach)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_REQUIRED');
        qrPost($this->kasir, $attach + ['approval_token' => qrToken($this->kasir, $this->owner, qrBinds($attach))])
            ->assertOk()->assertJson(['mode' => 'attach']);

        $price = ['mode' => 'price', 'code' => 'P000011', 'product_id' => $this->lakban->id, 'price' => 7000];
        qrPost($this->kasir, $price)->assertStatus(403)->assertJsonPath('error.code', 'APPROVAL_REQUIRED');
        qrPost($this->kasir, $price + ['approval_token' => qrToken($this->kasir, $this->admin, qrBinds($price))])
            ->assertOk()->assertJson(['price' => 7000]);
        expect(auditEvents('product.quick_registered')->pluck('approver_id')->all())->toBe([$this->owner->id, $this->admin->id]);

        // The screens of the stock people are not the Kasir's, token or not.
        $token = qrToken($this->kasir, $this->admin, qrBinds(qrNew()));
        qrPost($this->kasir, qrNew(['context' => 'receive', 'price' => null, 'opening_qty_milli' => null, 'approval_token' => $token]))->assertForbidden();
        qrPost($this->kasir, qrNew(['context' => 'count', 'price' => null, 'opening_qty_milli' => null, 'approval_token' => $token]))->assertForbidden();
        expect(DB::table('approvals')->whereNull('used_at')->count())->toBe(1);
    });

    it('does not spend the token of a user who is allowed directly, and lists no approver for the requester himself', function () {
        $token = qrToken($this->kasir, $this->admin, qrBinds(qrNew()));
        qrPost($this->admin, qrNew(['approval_token' => $token]))->assertOk();
        expect(DB::table('approvals')->whereNull('used_at')->count())->toBe(1)
            ->and(auditEvents('product.quick_registered')->sole()->approver_id)->toBeNull();
    });

    it('is closed to users without the permissions of the screen it comes from', function () {
        $this->postJson('/products/quick', qrNew() + ['client_uuid' => (string) Str::uuid(), 'context' => 'pos'])->assertUnauthorized();
        // A Kasir has no products.manage and no stock permissions; Terima and Hitung are the stock people's.
        qrPost($this->kasir, qrNew(['context' => 'receive']))->assertForbidden();
        // Another outlet's Admin is a stranger to this one only through R1 on documents; products are global.
        $lts2 = Outlet::factory()->create(['code' => 'LTS2']);
        $stranger = userWithRole('admin', [$lts2]);
        qrPost($stranger, qrNew())->assertOk()->assertJsonPath('number', fn ($n) => str_starts_with($n, 'SO-LTS2-'));
    });

    it('refuses to issue a number while numbering is blocked after a restore', function () {
        DB::table('system_identity')->insert(['app' => 'kasir-latansa', 'instance_id' => (string) Str::uuid(), 'environment' => 'disposable']);
        DB::table('system_identity')->update(['numbering_blocked' => true]);
        qrPost($this->admin, qrNew())->assertStatus(409)->assertJsonPath('error.code', 'NUMBERING_BLOCKED');
        qrPost($this->admin, qrNew(['context' => 'receive', 'price' => null, 'opening_qty_milli' => null]))->assertStatus(409)->assertJsonPath('error.code', 'NUMBERING_BLOCKED');
        // Attaching a barcode and filling a price issue no number.
        qrPost($this->admin, ['mode' => 'price', 'code' => 'P000011', 'product_id' => $this->lakban->id, 'price' => 5000])->assertOk();
        expect(Product::query()->count())->toBe(2)->and(DB::table('stock_documents')->count())->toBe(0);
    });

    it('lets a product registered on Kasir be received on Terima with the pack factor of its attached pack barcode', function () {
        $r = qrPost($this->admin, ['mode' => 'attach', 'code' => '8991234500147', 'product_id' => $this->pulpen->id, 'pack_id' => $this->dus])->assertOk();
        // Receiving 2 Dus of 12 adds 24 pcs (BR-02, BR-15).
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->pulpen->id, 'pack_id' => $this->dus, 'entered_qty_milli' => 2000, 'unit_cost' => 12_000]]));
        expect(qrBalance($this->pulpen->id))->qty_milli->toBe(24_000)->value->toBe(24_000)
            ->and($r->json('pack_id'))->toBe($this->dus);
    });
});
