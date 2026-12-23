<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Permissions;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * FT-INV-01 (issue: reasons, BR-14 block with the available quantity, BR-15 value removal incl.
 * crossing zero, BK numbers, idempotency) and FT-INV-02 (counts: reserved number, system snapshot, blind
 * until the review, the BR-16 example, uncounted products unchanged, cancel, DOCUMENT_STATE, increase valuation).
 */

beforeEach(function () {
    $this->withoutVite(); // props are asserted here; the pages render in E2E-INV-01 and E2E-INV-02
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Andi']);
    $this->admin2 = userWithRole('admin', [$this->outlet], ['name' => 'Sari']);
    $this->kasir = userWithRole('cashier', [$this->outlet]);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->pulpen = Product::factory()->create(['name' => 'Pulpen gel', 'unit_id' => $pcs, 'price' => 5_000]);
    $this->spidol = Product::factory()->create(['name' => 'Spidol', 'unit_id' => $pcs]);
    $this->kantong = Product::factory()->create(['name' => 'Kantong', 'unit_id' => $pcs, 'track_stock' => false]);
    $this->dus = DB::table('product_packs')->insertGetId(['product_id' => $this->pulpen->id, 'name' => 'Dus', 'factor_milli' => 12_000, 'created_at' => now(), 'updated_at' => now()]);
});

function receive(Product $product, int $qty, int $cost): void
{
    DB::transaction(fn () => Receiving::post(test()->admin, test()->outlet, [['product_id' => $product->id, 'entered_qty_milli' => $qty * 1000, 'unit_cost' => $cost]]));
}

function countedStock(Product $product): object
{
    return DB::table('stock_balances')->where('product_id', $product->id)->first(['qty_milli', 'value']) ?? (object) ['qty_milli' => 0, 'value' => 0];
}

function issue(User $user, array $lines, array $extra = [])
{
    return test()->actingAs($user)->postJson('/stock/issue', $extra + ['client_uuid' => (string) Str::uuid(), 'reason' => 'rusak', 'lines' => $lines]);
}

function countCall(User $user, string $method, string $uri, array $body = [])
{
    return test()->actingAs($user)->json($method, $uri, ['client_uuid' => (string) Str::uuid()] + $body);
}

function startCount(User $user): int
{
    return countCall($user, 'POST', '/stock/counts')->assertOk()->json('document_id');
}

function countLine(User $user, int $count, Product $product, int $qty, ?int $version = null)
{
    return countCall($user, 'PUT', "/stock/counts/$count/lines", ['product_id' => $product->id, 'counted_qty_milli' => $qty * 1000, 'version' => $version]);
}

/** The system quantity the sheet stored for a line; the count is blind, so no reply carries it (BR-16). */
function snapshotOf(int $count, Product $product): int
{
    return (int) DB::table('stock_count_lines')->where('stock_document_id', $count)->where('product_id', $product->id)->value('system_qty_milli');
}

function reviewCount(User $user, int $count): void
{
    countCall($user, 'POST', "/stock/counts/$count/review")->assertOk();
}

/** The lines of the count sheet as the page carries them. */
function sheetLines(User $user, int $count): array
{
    return test()->actingAs($user)->get("/stock/counts/$count")->assertOk()->viewData('page')['props']['lines'];
}

describe('FT-INV-01 (issue)', function () {
    it('issues with a reason, removes value by the moving average and numbers BK, idempotently', function () {
        receive($this->pulpen, 15, 2_200); // 15 pcs, 33.000
        $key = (string) Str::uuid();
        $first = issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 4000]], ['client_uuid' => $key, 'reason' => 'dipakai'])
            ->assertOk()->assertJson(['replayed' => false, 'products' => 1]);
        issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 4000]], ['client_uuid' => $key, 'reason' => 'dipakai'])
            ->assertOk()->assertJson(['replayed' => true, 'number' => $first->json('number')]);

        expect($first->json('number'))->toStartWith('BK-LTS1-')
            ->and(countedStock($this->pulpen))->qty_milli->toBe(11_000)->value->toBe(24_200) // mulDiv(33.000, 4, 15) = 8.800
            ->and(DB::table('stock_document_lines')->where('stock_document_id', $first->json('document_id'))->value('value'))->toBe(8_800)
            ->and(DB::table('stock_documents')->where('type', 'BK')->value('reason'))->toBe('dipakai')
            ->and(auditEvents('stock.issued'))->toHaveCount(1);

        // A Dus of 12 is issued as 12 pcs; the rest of the balance goes with the whole value.
        receive($this->pulpen, 1, 2_200);
        issue($this->admin, [['product_id' => $this->pulpen->id, 'pack_id' => $this->dus, 'entered_qty_milli' => 1000]])->assertOk();
        expect(countedStock($this->pulpen))->qty_milli->toBe(0)->value->toBe(0);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('blocks issues beyond the balance with the available quantity, listing every short product', function () {
        receive($this->pulpen, 3, 2_000);
        issue($this->admin, [
            ['product_id' => $this->pulpen->id, 'entered_qty_milli' => 2000],
            ['product_id' => $this->pulpen->id, 'entered_qty_milli' => 2000],
            ['product_id' => $this->spidol->id, 'entered_qty_milli' => 1000],
        ])->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('error.message', 'Stok Pulpen gel tidak cukup. Tersedia 3 pcs.')
            ->assertJsonCount(2, 'error.details.lines');
        expect(countedStock($this->pulpen)->qty_milli)->toBe(3_000)->and(DB::table('stock_documents')->where('type', 'BK')->count())->toBe(0);
    });

    it('crosses zero at the last purchase cost when the outlet allows negative stock', function () {
        $this->outlet->forceFill(['allow_negative_stock' => true])->save();
        receive($this->pulpen, 1, 3_000);
        receive($this->pulpen, 2, 3_500); // 3 pcs, 10.000; last cost 3.500 a piece
        issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 5000]])->assertOk();
        expect(countedStock($this->pulpen))->qty_milli->toBe(-2_000)->value->toBe(-7_000);
        expect(Artisan::call('kasir:integrity'))->toBe(0);
    });

    it('validates reasons, notes, quantities, packs and untracked products', function () {
        receive($this->pulpen, 5, 2_000);
        issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 1000]], ['reason' => 'lainnya'])
            ->assertStatus(422)->assertJsonPath('error.fields.note', ['Tulis alasan pengeluaran.']);
        issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 1000]], ['reason' => 'dijual'])->assertStatus(422);
        issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 500]])
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.entered_qty_milli' => ['Jumlah tidak valid.']]);
        issue($this->admin, [['product_id' => $this->kantong->id, 'entered_qty_milli' => 1000]])
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.product_id' => ['Stok produk ini tidak dicatat.']]);
        issue($this->admin, [['product_id' => $this->spidol->id, 'pack_id' => $this->dus, 'entered_qty_milli' => 1000]])
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.pack_id' => ['Kemasan tidak valid.']]);
        issue($this->kasir, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 1000]])->assertForbidden();
        expect(DB::table('stock_documents')->where('type', 'BK')->count())->toBe(0);
    });

    it('renders the issue page with the reasons and the stock card product first', function () {
        receive($this->pulpen, 5, 2_000);
        $this->actingAs($this->admin)->get("/stock/issue?product={$this->pulpen->id}")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('stock/issue')->where('reasons', ['dipakai', 'rusak', 'kedaluwarsa', 'hilang', 'sampel', 'retur_pemasok', 'lainnya'])
            ->where('product.name', 'Pulpen gel')->where('product.stockMilli', 5000)->where('outlet.allowNegativeStock', false));
    });
});

describe('FT-INV-02 (counts)', function () {
    it('reserves the number at start, snapshots the system quantity and applies the BR-16 example', function () {
        receive($this->pulpen, 10, 2_000); // 10 pcs, 20.000
        receive($this->spidol, 4, 1_000);
        $count = startCount($this->admin);
        $number = DB::table('stock_documents')->where('id', $count)->value('number');
        expect($number)->toStartWith('SO-LTS1-')->and(DB::table('stock_documents')->where('id', $count)->value('status'))->toBe('DRAFT');

        countLine($this->admin, $count, $this->pulpen, 9)->assertOk()->assertJson(['version' => 1]);
        expect(snapshotOf($count, $this->pulpen))->toBe(10_000);

        // Two sold while counting: balance 8, value 16.000.
        $this->actingAs($this->admin)->post('/shifts', ['opening_float' => 0, 'client_uuid' => (string) Str::uuid()]);
        $this->actingAs($this->admin)->postJson('/pos/checkout', [
            'client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->pulpen->id, 'qty_milli' => 2000, 'expected_price' => 5_000]],
            'payments' => [['payment_method_id' => DB::table('payment_methods')->where('kind', 'cash')->value('id'), 'tendered' => 10_000]],
        ])->assertOk();

        reviewCount($this->admin, $count);
        $this->actingAs($this->admin)->get("/stock/counts/$count")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('stock/count')->where('lines.0.deltaMilli', -1000)->where('lines.0.currentMilli', 8000)->where('lines.0.afterMilli', 7000)
            ->where('can.post', true));

        countCall($this->admin, 'POST', "/stock/counts/$count/post")->assertOk()->assertJson(['number' => $number, 'adjusted' => 1]);
        expect(countedStock($this->pulpen))->qty_milli->toBe(7_000)->value->toBe(14_000)
            ->and(countedStock($this->spidol))->qty_milli->toBe(4_000)->value->toBe(4_000) // uncounted: unchanged
            ->and(DB::table('stock_movements')->where('type', 'COUNT')->count())->toBe(1)
            ->and(DB::table('stock_count_lines')->value('delta_qty_milli'))->toBe(-1000)
            ->and(auditEvents('stock_count.posted'))->toHaveCount(1);
        expect(Artisan::call('kasir:integrity'))->toBe(0);

        $this->actingAs($this->admin)->get("/stock/documents/$number")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('stock/document')->where('countLines.0.deltaMilli', -1000));
    });

    it('values increases at the current average and refuses edits after post or cancel', function () {
        receive($this->pulpen, 10, 2_000);
        $count = startCount($this->admin);
        $line = countLine($this->admin, $count, $this->pulpen, 12)->assertOk();
        reviewCount($this->admin, $count);
        countCall($this->admin, 'POST', "/stock/counts/$count/post")->assertOk();
        expect(countedStock($this->pulpen))->qty_milli->toBe(12_000)->value->toBe(24_000);

        countLine($this->admin, $count, $this->pulpen, 11, 1)->assertStatus(409)->assertJsonPath('error.message', 'Dokumen ini sudah diposting.');
        countCall($this->admin, 'DELETE', "/stock/counts/$count/lines/{$line->json('line_id')}")->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_STATE');
        countCall($this->admin, 'POST', "/stock/counts/$count/cancel")->assertStatus(409);

        $other = startCount($this->admin);
        countLine($this->admin, $other, $this->pulpen, 1)->assertOk();
        countCall($this->admin, 'POST', "/stock/counts/$other/cancel")->assertOk()->assertJson(['status' => 'CANCELLED']);
        countCall($this->admin, 'POST', "/stock/counts/$other/post")->assertStatus(409)->assertJsonPath('error.message', 'Dokumen ini sudah dibatalkan.');
        expect(countedStock($this->pulpen)->qty_milli)->toBe(12_000)->and(auditEvents('stock_count.cancelled'))->toHaveCount(1);
    });

    it('updates lines by version, refuses a stale version and deletes lines', function () {
        receive($this->pulpen, 10, 2_000);
        $count = startCount($this->admin);
        countLine($this->admin, $count, $this->pulpen, 3)->assertOk()->assertJson(['version' => 1]);
        countLine($this->admin2, $count, $this->pulpen, 5)->assertStatus(409)->assertJsonPath('error.message', 'Data ini baru diubah oleh Andi. Muat ulang lalu terapkan lagi.');
        $line = countLine($this->admin2, $count, $this->pulpen, 5, 1)->assertOk()->assertJson(['version' => 2, 'counted_qty_milli' => 5000]);
        countLine($this->admin, $count, $this->pulpen, 4, 1)->assertStatus(409)->assertJsonPath('error.code', 'STALE_VERSION');

        countCall($this->admin, 'DELETE', "/stock/counts/$count/lines/{$line->json('line_id')}")->assertOk()->assertJson(['deleted' => true]);
        countCall($this->admin, 'POST', "/stock/counts/$count/post")->assertStatus(422)->assertJsonPath('error.fields.lines', ['Belum ada barang yang dihitung.']);
        countLine($this->admin, $count, $this->kantong, 1)->assertStatus(422)->assertJsonPath('error.fields.product_id', ['Stok produk ini tidak dicatat.']);
        countCall($this->admin, 'PUT', "/stock/counts/$count/lines", ['product_id' => $this->pulpen->id, 'counted_qty_milli' => 1500])
            ->assertStatus(422)->assertJsonPath('error.fields.counted_qty_milli', ['Jumlah tidak valid.']);
    });

    it('refuses a count decrease below zero while negative stock is blocked', function () {
        receive($this->pulpen, 10, 2_000);
        $count = startCount($this->admin);
        countLine($this->admin, $count, $this->pulpen, 0)->assertOk(); // system 10 → delta −10
        reviewCount($this->admin, $count);
        issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 5000]])->assertOk(); // balance 5
        countCall($this->admin, 'POST', "/stock/counts/$count/post")->assertStatus(409)->assertJsonPath('error.code', 'INSUFFICIENT_STOCK');
        expect(countedStock($this->pulpen)->qty_milli)->toBe(5_000);
    });

    it('refuses to post a line whose product was counted by another document after it (KASIR-DEF-006)', function () {
        receive($this->pulpen, 10, 2_000);
        // Two counts find the same 2 missing pcs: the first posted wins, the second would take them off again.
        $a = startCount($this->admin);
        countLine($this->admin, $a, $this->pulpen, 8)->assertOk();
        expect(snapshotOf($a, $this->pulpen))->toBe(10_000);
        countLine($this->admin, $a, $this->spidol, 0)->assertOk();
        reviewCount($this->admin, $a);
        $b = startCount($this->admin2);
        countLine($this->admin2, $b, $this->pulpen, 8)->assertOk();
        reviewCount($this->admin2, $b);
        countCall($this->admin2, 'POST', "/stock/counts/$b/post")->assertOk()->assertJson(['adjusted' => 1]);
        expect(countedStock($this->pulpen)->qty_milli)->toBe(8_000);

        $movements = DB::table('stock_movements')->count();
        countCall($this->admin, 'POST', "/stock/counts/$a/post")->assertStatus(422)
            ->assertJsonPath('error.fields.lines', ['Stok Pulpen gel sudah dihitung ulang oleh dokumen lain setelah baris ini disimpan. Simpan ulang jumlahnya, lalu posting lagi.']);
        expect(countedStock($this->pulpen)->qty_milli)->toBe(8_000)->and(DB::table('stock_movements')->count())->toBe($movements)
            ->and(DB::table('stock_documents')->where('id', $a)->value('status'))->toBe('DRAFT');
        // The sheet marks the line so it is counted again; the other line is not marked.
        $flags = fn () => collect($this->actingAs($this->admin)->get("/stock/counts/$a")->assertOk()->viewData('page')['props']['lines'])
            ->mapWithKeys(fn ($l) => [$l['productId'] => $l['recounted']])->all();
        expect($flags())->toBe([$this->spidol->id => false, $this->pulpen->id => true]);

        // Saving the line again, even with the same quantity, takes a new snapshot; the post then adjusts nothing twice.
        countLine($this->admin, $a, $this->pulpen, 8, 1)->assertOk()->assertJson(['version' => 2]);
        expect(snapshotOf($a, $this->pulpen))->toBe(8_000);
        expect($flags()[$this->pulpen->id])->toBeFalse();
        countCall($this->admin, 'POST', "/stock/counts/$a/post")->assertOk()->assertJson(['adjusted' => 0]);
        expect(countedStock($this->pulpen)->qty_milli)->toBe(8_000);

        // A one-line correction counts as another document too.
        $c = startCount($this->admin);
        countLine($this->admin, $c, $this->pulpen, 6)->assertOk();
        reviewCount($this->admin, $c);
        $this->actingAs($this->admin)->postJson('/stock/corrections', ['client_uuid' => (string) Str::uuid(), 'product_id' => $this->pulpen->id, 'counted_qty_milli' => 6_000])->assertOk();
        countCall($this->admin, 'POST', "/stock/counts/$c/post")->assertStatus(422);
        expect(countedStock($this->pulpen)->qty_milli)->toBe(6_000);
        expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());
    });

    it('keeps the snapshot when a line is saved again with the same quantity (KASIR-DEF-006)', function () {
        receive($this->pulpen, 10, 2_000);
        $count = startCount($this->admin);
        countLine($this->admin, $count, $this->pulpen, 8)->assertOk(); // 8 on the shelf while the system says 10
        issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 1000]])->assertOk(); // 1 more leaves: 9 in the system, 7 on the shelf

        countLine($this->admin, $count, $this->pulpen, 8, 1)->assertOk()->assertJson(['version' => 2]);
        expect(snapshotOf($count, $this->pulpen))->toBe(10_000);
        reviewCount($this->admin, $count);
        countCall($this->admin, 'POST', "/stock/counts/$count/post")->assertOk();
        expect(countedStock($this->pulpen)->qty_milli)->toBe(7_000);

        // A new quantity is a new physical count with a new snapshot.
        $next = startCount($this->admin);
        countLine($this->admin, $next, $this->pulpen, 5)->assertOk();
        issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 1000]])->assertOk(); // system 6
        countLine($this->admin, $next, $this->pulpen, 4, 1)->assertOk();
        expect(snapshotOf($next, $this->pulpen))->toBe(6_000);
    });

    it('sends no system quantity before the review, to anyone, in any reply of the sheet (BR-16)', function () {
        receive($this->pulpen, 10, 2_000);
        $owner = userWithRole('owner', []);
        $count = startCount($this->admin);
        $reply = countLine($this->admin, $count, $this->pulpen, 7)->assertOk();
        expect($reply->json())->toHaveKeys(['line_id', 'product_id', 'counted_qty_milli', 'version', 'replayed'])->toHaveCount(5);
        // The same quantity again and a new one: still nothing about the system.
        expect(countLine($this->admin, $count, $this->pulpen, 7, 1)->assertOk()->json())->toHaveCount(5)->not->toHaveKey('system_qty_milli');

        foreach ([$this->admin, $this->admin2, $owner] as $viewer) {
            $line = sheetLines($viewer, $count)[0];
            expect($line)->toMatchArray(['countedMilli' => 7_000, 'systemMilli' => null, 'deltaMilli' => null, 'currentMilli' => null, 'afterMilli' => null]);
            $this->actingAs($viewer)->get("/stock/counts/$count")->assertInertia(fn (Assert $p) => $p->where('count.reviewed', false));
        }
        // The catalog the sheet loads carries no stock; the one of the other stock screens still does.
        $blind = $this->actingAs($this->admin)->getJson('/catalog?for=count')->assertOk();
        expect(collect($blind->json('products'))->every(fn ($p) => ! array_key_exists('stockMilli', $p)))->toBeTrue()
            ->and(collect($this->getJson('/catalog')->json('products'))->firstWhere('id', $this->pulpen->id)['stockMilli'])->toBe(10_000);

        // Posting needs the review first, whatever the stock is.
        issue($this->admin, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 9000]])->assertOk();
        $refused = countCall($this->admin, 'POST', "/stock/counts/$count/post")->assertStatus(422)
            ->assertJsonPath('error.fields.lines', ['Tinjau selisih dulu sebelum memposting.']);
        expect($refused->getContent())->not->toContain('available_milli')
            ->and(DB::table('stock_documents')->where('id', $count)->value('status'))->toBe('DRAFT');
    });

    it('opens the review once, audited, for holders of stock.count_post only', function () {
        receive($this->pulpen, 10, 2_000);
        $count = startCount($this->admin);
        countCall($this->admin, 'POST', "/stock/counts/$count/review")->assertStatus(422)->assertJsonPath('error.fields.lines', ['Belum ada barang yang dihitung.']);
        countLine($this->admin, $count, $this->pulpen, 7)->assertOk();

        countCall($this->kasir, 'POST', "/stock/counts/$count/review")->assertForbidden();
        $outsider = userWithRole('admin', [Outlet::factory()->create(['code' => 'LTS2'])]);
        countCall($outsider, 'POST', "/stock/counts/$count/review")->assertNotFound();
        expect(auditEvents('stock_count.reviewed'))->toHaveCount(0);

        $key = (string) Str::uuid();
        foreach ([false, true] as $replayed) {
            $this->actingAs($this->admin)->postJson("/stock/counts/$count/review", ['client_uuid' => $key])->assertOk()->assertJson(['document_id' => $count, 'replayed' => $replayed]);
        }
        countCall($this->admin2, 'POST', "/stock/counts/$count/review")->assertOk();
        expect(auditEvents('stock_count.reviewed'))->toHaveCount(1)
            ->and(auditEvents('stock_count.reviewed')->sole()->user_id)->toBe($this->admin->id);
        expect(sheetLines($this->admin2, $count)[0])->toMatchArray(['systemMilli' => 10_000, 'deltaMilli' => -3_000, 'currentMilli' => 10_000, 'afterMilli' => 7_000]);

        // A reviewed count is still blind for a counter who may not post.
        $contract = Permissions::contract();
        $contract['roles']['admin']['grants'] = array_values(array_diff($contract['roles']['admin']['grants'], ['stock.count_post']));
        (new ReflectionProperty(Permissions::class, 'contract'))->setValue(null, $contract);
        try {
            expect(sheetLines($this->admin2, $count)[0])->toMatchArray(['countedMilli' => 7_000, 'systemMilli' => null, 'deltaMilli' => null, 'currentMilli' => null, 'afterMilli' => null]);
            countCall($this->admin2, 'POST', "/stock/counts/$count/review")->assertForbidden();
            countCall($this->admin2, 'POST', "/stock/counts/$count/post")->assertForbidden();
        } finally {
            Permissions::forget();
        }

        // The mark belongs to this count alone.
        $other = startCount($this->admin);
        countLine($this->admin, $other, $this->pulpen, 9)->assertOk();
        expect(sheetLines($this->admin, $other)[0]['systemMilli'])->toBeNull();

        countCall($this->admin, 'POST', "/stock/counts/$count/post")->assertOk();
        countCall($this->admin, 'POST', "/stock/counts/$count/review")->assertStatus(409)->assertJsonPath('error.code', 'DOCUMENT_STATE');
    });

    it('audits every change of a line after the review with the old and the new quantity', function () {
        receive($this->pulpen, 10, 2_000);
        receive($this->spidol, 4, 1_000);
        $count = startCount($this->admin);
        countLine($this->admin, $count, $this->pulpen, 7)->assertOk();
        countLine($this->admin, $count, $this->pulpen, 8, 1)->assertOk();
        expect(auditEvents('stock_count.line_changed'))->toHaveCount(0); // counting itself is not a change
        reviewCount($this->admin, $count);

        countLine($this->admin2, $count, $this->pulpen, 10, 2)->assertOk();
        $line = countLine($this->admin, $count, $this->spidol, 4)->assertOk()->json('line_id');
        countLine($this->admin, $count, $this->pulpen, 10, 3)->assertOk(); // the same quantity: nothing changed
        countCall($this->admin, 'DELETE', "/stock/counts/$count/lines/$line")->assertOk();
        $changes = auditEvents('stock_count.line_changed');
        expect($changes->map(fn ($a) => [$a->user_id, $a->data['product'], $a->data['from_qty_milli'], $a->data['to_qty_milli']])->all())->toBe([
            [$this->admin2->id, $this->pulpen->code, 8_000, 10_000],
            [$this->admin->id, $this->spidol->code, null, 4_000],
            [$this->admin->id, $this->spidol->code, 4_000, null],
        ]);

        countCall($this->admin, 'POST', "/stock/counts/$count/post")->assertOk()->assertJson(['adjusted' => 0]);
        expect(countedStock($this->pulpen)->qty_milli)->toBe(10_000);
    });

    it('never shows the system quantities of a cancelled count, on the sheet or the document (BR-16)', function () {
        receive($this->pulpen, 10, 2_000);
        $count = startCount($this->admin);
        countLine($this->admin, $count, $this->pulpen, 7)->assertOk();
        reviewCount($this->admin, $count);
        countCall($this->admin, 'POST', "/stock/counts/$count/cancel")->assertOk();
        $number = DB::table('stock_documents')->where('id', $count)->value('number');

        foreach ([$this->admin, userWithRole('owner', [])] as $viewer) {
            expect(sheetLines($viewer, $count)[0])->toMatchArray(['countedMilli' => 7_000, 'systemMilli' => null, 'deltaMilli' => null, 'currentMilli' => null, 'afterMilli' => null]);
            $this->actingAs($viewer)->get("/stock/documents/$number")->assertOk()->assertInertia(fn (Assert $p) => $p
                ->where('countLines.0.countedMilli', 7_000)->where('countLines.0.systemMilli', null)->where('countLines.0.deltaMilli', null));
        }
    });

    it('lists counts with drafts first and scopes them to the outlet and the permission', function () {
        $draft = startCount($this->admin);
        $posted = startCount($this->admin);
        countLine($this->admin, $posted, $this->spidol, 0)->assertOk();
        reviewCount($this->admin, $posted);
        countCall($this->admin, 'POST', "/stock/counts/$posted/post")->assertOk();
        $this->actingAs($this->admin)->get('/stock/counts')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('stock/counts')->where('counts.total', 2)->where('counts.data.0.id', $draft)->where('counts.data.1.status', 'POSTED'));
        $this->actingAs($this->admin)->get('/stock/counts?status=POSTED')->assertInertia(fn (Assert $p) => $p->where('counts.total', 1));

        $outsider = userWithRole('admin', [Outlet::factory()->create(['code' => 'LTS2'])]);
        $this->actingAs($outsider)->get("/stock/counts/$draft")->assertNotFound();
        countCall($outsider, 'POST', "/stock/counts/$draft/cancel")->assertNotFound();
        $this->actingAs($this->kasir)->get('/stock/counts')->assertForbidden();
    });
});
