<?php

use App\Models\Outlet;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ProductPhotos;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * FT-INV-01 (receiving), FT-OPS-01 (integrity) and FT-LIST-01 (stock), docs/06 §4: receiving C-04
 * over HTTP, the stock list and card, the documents and kasir:integrity against PostgreSQL 18.
 * Parallel receipts are in tests/Concurrency/ReceivingRaceTest.php.
 */

beforeEach(function () {
    $this->withoutVite(); // props are asserted here; the pages render in E2E-INV-01
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1']);
    $this->other = Outlet::factory()->create(['code' => 'LTS2']);
    $this->admin = userWithRole('admin', [$this->outlet]);
    $this->kasir = userWithRole('cashier', [$this->outlet]);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $this->pulpen = Product::factory()->create(['name' => 'Pulpen gel', 'unit_id' => $pcs, 'min_stock_milli' => 24_000]);
    $this->spidol = Product::factory()->create(['name' => 'Spidol', 'unit_id' => $pcs]);
    $this->kantong = Product::factory()->create(['name' => 'Kantong', 'unit_id' => $pcs, 'track_stock' => false]);
    $this->dus = DB::table('product_packs')->insertGetId(['product_id' => $this->pulpen->id, 'name' => 'Dus', 'factor_milli' => 12_000, 'created_at' => now(), 'updated_at' => now()]);
});

/** A receiving request body; lines as [product, entered qty in thousandths, cost per entered unit, pack?]. */
function receipt(array $lines, array $header = [], ?string $key = null): array
{
    return [
        'client_uuid' => $key ?? (string) Str::uuid(),
        'lines' => array_map(fn ($l) => array_filter(['product_id' => $l[0]->id, 'entered_qty_milli' => $l[1], 'unit_cost' => $l[2], 'pack_id' => $l[3] ?? null], fn ($v) => $v !== null), $lines),
    ] + $header;
}

function stockOf(Product $product, ?int $outletId = null): ?object
{
    return DB::table('stock_balances')->where('product_id', $product->id)->when($outletId, fn ($q, $id) => $q->where('outlet_id', $id))->first();
}

function expectIntegrity(): void
{
    expect(Artisan::call('kasir:integrity'))->toBe(0, Artisan::output());
}

describe('FT-INV-01 (receiving)', function () {
    it('posts a receipt with a pack and costs per entered unit, sets the last cost and audits it', function () {
        $r = $this->actingAs($this->admin)->postJson('/stock/receive', receipt([
            [$this->pulpen, 2_000, 42_000, $this->dus],
            [$this->spidol, 10_000, 7_000],
        ], ['supplier_name' => '  Toko  Sumber ', 'reference_no' => 'SJ-17']));

        $r->assertOk()->assertJson(['products' => 2, 'replayed' => false]);
        expect($r->json('number'))->toMatch('/^TB-LTS1-\d{6}-0001$/');
        expect(stockOf($this->pulpen))->qty_milli->toBe(24_000)->value->toBe(84_000)->last_cost_value->toBe(84_000)->last_cost_qty_milli->toBe(24_000)
            ->and(stockOf($this->spidol))->qty_milli->toBe(10_000)->value->toBe(70_000);
        $doc = DB::table('stock_documents')->sole();
        expect($doc)->status->toBe('POSTED')->supplier_name->toBe('Toko Sumber')->reference_no->toBe('SJ-17')->created_by->toBe($this->admin->id);
        expect(DB::table('stock_document_lines')->orderBy('line_no')->get(['pack_name', 'entered_qty_milli', 'qty_milli', 'unit_cost', 'value'])->map(fn ($l) => (array) $l)->all())->toBe([
            ['pack_name' => 'Dus', 'entered_qty_milli' => 2_000, 'qty_milli' => 24_000, 'unit_cost' => 42_000, 'value' => 84_000],
            ['pack_name' => null, 'entered_qty_milli' => 10_000, 'qty_milli' => 10_000, 'unit_cost' => 7_000, 'value' => 70_000],
        ]);
        expect(auditEvents('stock.received'))->toHaveCount(1);
        expectIntegrity();
    });

    it('averages a second receipt by total value (BR-15)', function () {
        $this->actingAs($this->admin)->postJson('/stock/receive', receipt([[$this->spidol, 10_000, 2_000]]))->assertOk();
        $this->actingAs($this->admin)->postJson('/stock/receive', receipt([[$this->spidol, 5_000, 2_600]]))->assertOk();

        expect(stockOf($this->spidol))->qty_milli->toBe(15_000)->value->toBe(33_000)->last_cost_value->toBe(13_000)->last_cost_qty_milli->toBe(5_000);
        expect(DB::table('stock_documents')->orderBy('id')->pluck('number')->map(fn ($n) => substr($n, -4))->all())->toBe(['0001', '0002']);
        expectIntegrity();
    });

    it('requires a cost per line while costing is on and values an uncosted line without touching the last cost when off', function () {
        $this->actingAs($this->admin)->postJson('/stock/receive', receipt([[$this->spidol, 5_000, null]]))
            ->assertStatus(422)->assertJsonPath('error.fields', ['lines.0.unit_cost' => ['Harga beli wajib diisi.']]);
        expect(DB::table('stock_documents')->count())->toBe(0);

        config(['kasir.flags.KASIR_COSTING' => 'off']);
        $this->actingAs($this->admin)->postJson('/stock/receive', receipt([[$this->spidol, 5_000, null]]))->assertOk();
        expect(DB::table('stock_document_lines')->sole())->cost_missing->toBeTrue()->value->toBe(0);

        $this->actingAs($this->admin)->postJson('/stock/receive', receipt([[$this->spidol, 10_000, 2_000]]))->assertOk();
        $this->actingAs($this->admin)->postJson('/stock/receive', receipt([[$this->spidol, 5_000, null]]))->assertOk();
        // BR-17: the current average (20.000 over 15 pcs) values 5 pcs at 6.667; the last cost stays 20.000/10.
        expect(DB::table('stock_document_lines')->orderByDesc('id')->first())->cost_missing->toBeFalse()->value->toBe(6_667);
        expect(stockOf($this->spidol))->qty_milli->toBe(20_000)->value->toBe(26_667)->last_cost_value->toBe(20_000)->last_cost_qty_milli->toBe(10_000);
        expectIntegrity();
    });

    it('refuses untracked, inactive and foreign-pack lines and fractional packs, writing nothing', function () {
        $foreign = DB::table('product_packs')->insertGetId(['product_id' => $this->spidol->id, 'name' => 'Pak', 'factor_milli' => 10_000, 'created_at' => now(), 'updated_at' => now()]);
        $inactive = Product::factory()->create(['is_active' => false]);

        $this->actingAs($this->admin)->postJson('/stock/receive', receipt([
            [$this->kantong, 1_000, 100],
            [$inactive, 1_000, 100],
            [$this->pulpen, 1_000, 100, $foreign],
            [$this->pulpen, 1_500, 100, $this->dus],
            [$this->spidol, 1_500, 100],
        ]))->assertStatus(422)->assertJsonPath('error.fields', [
            'lines.0.product_id' => ['Stok produk ini tidak dicatat.'],
            'lines.1.product_id' => ['Produk tidak ditemukan atau tidak aktif.'],
            'lines.2.pack_id' => ['Kemasan tidak valid.'],
            'lines.3.entered_qty_milli' => ['Jumlah tidak valid.'],
            'lines.4.entered_qty_milli' => ['Jumlah tidak valid.'],
        ]);
        expect(DB::table('stock_documents')->count())->toBe(0)
            ->and(DB::table('stock_movements')->count())->toBe(0)
            ->and(DB::table('document_sequences')->count())->toBe(0)
            ->and(DB::table('idempotency_keys')->count())->toBe(0);
    });

    it('replays the same key, refuses it with other data and never trusts client values', function () {
        $body = receipt([[$this->spidol, 3_000, 1_000]]) + ['outlet_id' => $this->other->id, 'value' => 1, 'number' => 'TB-X', 'user_id' => $this->kasir->id];
        $first = $this->actingAs($this->admin)->postJson('/stock/receive', $body)->assertOk();
        $again = $this->actingAs($this->admin)->postJson('/stock/receive', $body)->assertOk()->assertJson(['replayed' => true]);
        expect($again->json('number'))->toBe($first->json('number'));

        $changed = $body;
        $changed['lines'][0]['entered_qty_milli'] = 4_000;
        $this->actingAs($this->admin)->postJson('/stock/receive', $changed)->assertStatus(409)->assertJsonPath('error.code', 'IDEMPOTENCY_CONFLICT');

        expect(DB::table('stock_documents')->sole())->outlet_id->toBe($this->outlet->id)->created_by->toBe($this->admin->id)
            ->and(stockOf($this->spidol))->outlet_id->toBe($this->outlet->id)->value->toBe(3_000)
            ->and(stockOf($this->spidol, $this->other->id))->toBeNull();
        expectIntegrity();
    });

    it('lets only holders of stock.receive receive', function () {
        $this->actingAs($this->kasir)->postJson('/stock/receive', receipt([[$this->spidol, 1_000, 1_000]]))->assertForbidden();
        $this->actingAs($this->kasir)->get('/stock/receive')->assertForbidden();
        expect(DB::table('stock_documents')->count())->toBe(0);
    });

    it('opens the receiving screen with supplier suggestions of this outlet, newest first', function () {
        foreach (['Pemasok A', 'Pemasok B', 'Pemasok A'] as $name) {
            $this->actingAs($this->admin)->postJson('/stock/receive', receipt([[$this->spidol, 1_000, 1_000]], ['supplier_name' => $name]))->assertOk();
        }
        $this->actingAs($this->admin)->get('/stock/receive')->assertInertia(fn (Assert $page) => $page
            ->component('stock/receive')->where('suppliers', ['Pemasok A', 'Pemasok B'])->where('outlet.id', $this->outlet->id));
    });
});

describe('Stock views', function () {
    beforeEach(function () {
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [
            ['product_id' => $this->pulpen->id, 'entered_qty_milli' => 20_000, 'unit_cost' => 3_000],
            ['product_id' => $this->spidol->id, 'entered_qty_milli' => 50_000, 'unit_cost' => 7_000],
        ], ['supplier_name' => 'Pemasok A']));
    });

    it('is closed to the Kasir role, which lacks stock.view', function () {
        foreach (['/stock', "/stock/items/{$this->pulpen->id}", '/stock/documents'] as $url) {
            $this->actingAs($this->kasir)->get($url)->assertForbidden();
        }
    });

    it('lists tracked balances with states, counts and an exact-code jump to the stock card', function () {
        $this->actingAs($this->admin)->get('/stock')->assertInertia(fn (Assert $page) => $page
            ->component('stock/index')
            ->where('stock.total', 2)
            ->where('stock.data.0.name', 'Pulpen gel')->where('stock.data.0.state', 'low')->where('stock.data.0.qtyMilli', 20_000)
            ->where('stock.data.1.state', 'ok')
            ->where('counts', ['low' => 1, 'negative' => 0, 'empty' => 0])
            ->missing('stock.data.0.value'));

        $this->actingAs($this->admin)->get('/stock?filter=low')->assertInertia(fn (Assert $page) => $page->where('stock.total', 1));
        $this->actingAs($this->admin)->get('/stock?q='.$this->spidol->code)->assertRedirect("/stock/items/{$this->spidol->id}");
        $this->actingAs($this->admin)->get('/stock?q=TIDAKADA&scan=1')->assertInertia(fn (Assert $page) => $page->where('scanMiss', 'TIDAKADA')->where('stock.total', 0));
    });

    it('shows the stock card with its ledger newest first and no values', function () {
        $this->actingAs($this->admin)->get("/stock/items/{$this->pulpen->id}")->assertInertia(fn (Assert $page) => $page
            ->component('stock/item')
            ->where('product.qtyMilli', 20_000)->where('product.state', 'low')
            ->where('ledger.total', 1)->where('ledger.data.0.type', 'RECEIVE')->where('ledger.data.0.document', true)
            ->where('can.edit', true)
            ->missing('ledger.data.0.value')->missing('product.value'));
    });

    it('lists documents with type and date filters and shows costs only with costing on (R8)', function () {
        $number = DB::table('stock_documents')->value('number');
        $this->actingAs($this->admin)->get('/stock/documents?type=TB')->assertInertia(fn (Assert $page) => $page
            ->component('stock/documents')->where('documents.total', 1)->where('documents.data.0.number', $number)->where('documents.data.0.lines', 2));
        $this->actingAs($this->admin)->get('/stock/documents?type=BK')->assertInertia(fn (Assert $page) => $page->where('documents.total', 0));
        $this->actingAs($this->admin)->get('/stock/documents?from=2026-01-01&to=2027-06-01')->assertSessionHasErrors(['to' => 'Rentang tanggal paling lama 366 hari.']);

        $this->actingAs($this->admin)->get("/stock/documents/$number")->assertInertia(fn (Assert $page) => $page
            ->component('stock/document')->where('showCost', true)->where('lines.0.unitCost', 3_000)->where('lines.0.value', 60_000)->where('document.total', 410_000)->where('document.supplier', 'Pemasok A'));
        config(['kasir.flags.KASIR_COSTING' => 'off']);
        $this->actingAs($this->admin)->get("/stock/documents/$number")->assertInertia(fn (Assert $page) => $page
            ->where('showCost', false)->where('lines.0.unitCost', null)->where('lines.0.value', null)->where('document.total', null));
    });

    it('shows an Admin Operasional the purchase prices of a receipt but no value of an issue or an unpriced line (R8)', function () {
        $owner = userWithRole('owner', [], ['name' => 'Bu Owner']);
        $see = fn (User $viewer, string $number): array => $this->actingAs($viewer)->get("/stock/documents/$number")->assertOk()->viewData('page')['props'];
        $costs = fn (array $props): array => [$props['showCost'], $props['document']['total'], $props['document']['unpriced'], array_map(fn ($l) => [$l['unitCost'], $l['value'], $l['costMissing']], $props['lines'])];

        // A receipt with one priced line and one valued at the average cost of the stock (3.000 a piece).
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [
            ['product_id' => $this->spidol->id, 'entered_qty_milli' => 2_000, 'unit_cost' => 4_000],
            ['product_id' => $this->pulpen->id, 'entered_qty_milli' => 5_000, 'unit_cost' => null],
        ]));
        $receipt = DB::table('stock_documents')->where('type', 'TB')->orderByDesc('id')->value('number');
        $average = (int) DB::table('stock_document_lines')->orderByDesc('id')->value('value');
        expect($average)->toBeGreaterThan(0)
            ->and($costs($see($this->admin, $receipt)))->toBe([true, 8_000, 1, [[4_000, 8_000, false], [null, null, false]]])
            ->and($costs($see($owner, $receipt)))->toBe([true, 8_000 + $average, 0, [[4_000, 8_000, false], [null, $average, false]]]);

        // Every issue is valued at HPP: rusak, a supplier return and a cancelled receipt alike.
        $issue = fn (array $extra) => $this->actingAs($this->admin)->postJson('/stock/issue', ['client_uuid' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 1_000]]] + $extra)->assertOk()->json('number');
        $first = DB::table('stock_documents')->where('type', 'TB')->orderBy('id')->value('number');
        $issues = [$issue(['reason' => 'rusak']), $issue(['reason' => 'retur_pemasok', 'receipt_number' => $first])];
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => Product::factory()->create()->id, 'entered_qty_milli' => 1_000, 'unit_cost' => 7_000]]));
        $cancelled = DB::table('stock_documents')->where('type', 'TB')->orderByDesc('id')->value('number');
        $issues[] = $this->actingAs($owner)->postJson("/stock/documents/$cancelled/cancel", ['client_uuid' => (string) Str::uuid()])->assertOk()->json('number');
        foreach ($issues as $number) {
            expect($costs($see($this->admin, $number)))->toBe([false, null, 0, [[null, null, false]]])
                ->and($see($owner, $number)['document']['total'])->toBeGreaterThan(0)
                ->and($see($owner, $number)['lines'][0]['value'])->toBeGreaterThan(0);
        }
        // The cancelled receipt keeps its entered price.
        expect($costs($see($this->admin, $cancelled)))->toBe([true, 7_000, 0, [[7_000, 7_000, false]]]);

        config(['kasir.flags.KASIR_COSTING' => 'off']);
        expect($costs($see($owner, $issues[0])))->toBe([false, null, 0, [[null, null, false]]])
            ->and($costs($see($owner, $receipt))[1])->toBeNull();
    });

    it('never shows a document of another outlet (R1)', function () {
        $elsewhere = userWithRole('admin', [$this->other]);
        DB::transaction(fn () => Receiving::post($elsewhere, $this->other, [['product_id' => $this->spidol->id, 'entered_qty_milli' => 1_000, 'unit_cost' => 1]]));
        $foreign = DB::table('stock_documents')->where('outlet_id', $this->other->id)->value('number');

        $this->actingAs($this->admin)->get("/stock/documents/$foreign")->assertNotFound();
        $this->actingAs($this->admin)->get('/stock/documents')->assertInertia(fn (Assert $page) => $page->where('documents.total', 1));
        $this->actingAs($this->admin)->get("/stock/items/{$this->spidol->id}")->assertInertia(fn (Assert $page) => $page->where('product.qtyMilli', 50_000)->where('ledger.total', 1));
    });
});

describe('FT-LIST-01 (stock)', function () {
    it('numbers page 2 from 26 and keeps the query count flat', function () {
        $pcs = Unit::query()->where('code', 'pcs')->value('id');
        Product::factory()->count(28)->create(['unit_id' => $pcs]);

        $this->actingAs($this->admin)->getJson('/stock?page=2')->assertOk()->assertJson(['from' => 26, 'total' => 30, 'nextPage' => null])->assertJsonCount(5, 'data');

        $count = function (int $page) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->getJson("/stock?page=$page")->assertOk();

            return count(DB::getQueryLog());
        };
        expect($count(2))->toBe($count(1));
    });
});

describe('FT-OPS-01 (integrity)', function () {
    it('passes on fixtures and fails on a corrupted balance, a missing sequence and a missing photo', function () {
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->spidol->id, 'entered_qty_milli' => 5_000, 'unit_cost' => 1_000]]));
        expect(Artisan::call('kasir:integrity', ['--json' => true]))->toBe(0);
        expect(json_decode(Artisan::output(), true))->ok->toBeTrue();

        DB::table('stock_balances')->where('product_id', $this->spidol->id)->update(['qty_milli' => 4_000]);
        expect(Artisan::call('kasir:integrity'))->toBe(1);
        expect(Artisan::output())->toContain('FAIL INV-01')->toContain('PASS NUMBERING')->toContain('Integrity: FAIL');
        DB::table('stock_balances')->where('product_id', $this->spidol->id)->update(['qty_milli' => 5_000]);

        DB::table('document_sequences')->delete();
        expect(Artisan::call('kasir:integrity'))->toBe(1);
        expect(Artisan::output())->toContain('FAIL NUMBERING')->toContain('PASS INV-01');
        DB::table('document_sequences')->insert(['outlet_id' => $this->outlet->id, 'doc_type' => 'TB', 'business_date' => DB::table('stock_documents')->value('business_date'), 'last_no' => 1]);

        Storage::fake('local');
        $sha = str_repeat('a', 64);
        foreach ([null, 'thumb'] as $variant) {
            Storage::disk('local')->put(ProductPhotos::path($sha, $variant), 'x');
        }
        $this->spidol->forceFill(['photo_sha256' => $sha])->save();
        expect(Artisan::call('kasir:integrity', ['--json' => true, '--snapshot' => true]))->toBe(1);
        $report = json_decode(Artisan::output(), true);
        expect(collect($report['checks'])->firstWhere('id', 'FILES'))->ok->toBeFalse()->samples->toBe([$sha])
            ->and($report['snapshot']['stock_balances'])->toBe(['rows' => 1, 'qty_milli' => 5_000, 'value' => 5_000]);
    });
});
