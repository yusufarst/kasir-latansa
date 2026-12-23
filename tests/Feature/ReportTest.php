<?php

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use App\Support\Backup\BackupKey;
use App\Support\Catalog\ReferenceData;
use App\Support\Reports\DateRange;
use App\Support\Shifts\ShiftCash;
use App\Support\Stock\Receiving;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * FT-RPT-01 (every BR-30 metric on a fixed dataset, WIB boundaries, costing only with flag and
 * permission) and FT-RPT-02 (Beranda equals the reports for each period; breakdowns add up to
 * Penjualan bersih; Selisih kas; low stock equals the list; voids excluded and listed; empty state;
 * constant query count).
 */

beforeEach(function () {
    $this->withoutVite(); // props are asserted here; the pages render in E2E-RPT-01 and E2E-OPS-01
    ReferenceData::install();
    $this->outlet = Outlet::factory()->create(['code' => 'LTS1', 'name' => 'Latansa Satu']);
    $this->owner = userWithRole('owner', [$this->outlet], ['name' => 'Bu Owner']);
    $this->admin = userWithRole('admin', [$this->outlet], ['name' => 'Andi']);
    $this->kasir = userWithRole('cashier', [$this->outlet], ['name' => 'Rina']);
    $pcs = Unit::query()->where('code', 'pcs')->value('id');
    $atk = Category::query()->create(['name' => 'ATK']);
    $bukuCat = Category::query()->create(['name' => 'Buku']);
    $this->pulpen = Product::factory()->create(['name' => 'Pulpen', 'price' => 5_000, 'unit_id' => $pcs, 'category_id' => $atk->id]);
    $this->buku = Product::factory()->create(['name' => 'Buku tulis', 'price' => 18_000, 'unit_id' => $pcs, 'category_id' => $bukuCat->id, 'min_stock_milli' => 5_000]);
    $this->jasa = Product::factory()->create(['name' => 'Fotokopi', 'price' => 500, 'unit_id' => $pcs, 'track_stock' => false, 'category_id' => null]);
    $this->cash = DB::table('payment_methods')->where('kind', 'cash')->value('id');
    $this->qris = DB::table('payment_methods')->where('name', 'QRIS')->value('id');
});

afterEach(fn () => Carbon::setTestNow());

function atWib(string $wib): void
{
    Carbon::setTestNow(CarbonImmutable::parse($wib, 'Asia/Jakarta'));
}

function reportSale(User $user, array $lines, int $method, ?int $tendered = null): string
{
    $total = array_sum(array_map(fn ($l) => $l[0]->price * $l[1], $lines));
    $payment = $method === test()->cash ? ['payment_method_id' => $method, 'tendered' => $tendered ?? $total] : ['payment_method_id' => $method, 'amount' => $total];

    return test()->actingAs($user)->postJson('/pos/checkout', [
        'client_uuid' => (string) Str::uuid(),
        'lines' => array_map(fn ($l) => ['product_id' => $l[0]->id, 'qty_milli' => $l[1] * 1000, 'expected_price' => $l[0]->price], $lines),
        'payments' => [$payment],
    ])->assertOk()->json('number');
}

/** `$n` stocked products (2 pcs worth 2.000 each; every product after the 700th is low: minimum 5 pcs). */
function reportManyProducts(int $n): void
{
    $unit = Unit::query()->where('code', 'pcs')->value('id');
    $rows = array_map(fn ($i) => ['code' => sprintf('M%05d', $i), 'name' => sprintf('Massal %05d', $i), 'unit_id' => $unit, 'price' => 1_000,
        'min_stock_milli' => $i > 700 ? 5_000 : 0, 'created_by' => test()->owner->id, 'created_at' => now(), 'updated_at' => now()], range(1, $n));
    foreach (array_chunk($rows, 500) as $chunk) {
        DB::table('products')->insert($chunk);
    }
    DB::statement('INSERT INTO stock_balances (outlet_id, product_id, qty_milli, value) SELECT ?, id, 2000, 2000 FROM products WHERE code LIKE ?', [test()->outlet->id, 'M%']);
}

/** @return list<list<string>> the rows of a downloaded CSV, the BOM removed */
function csvRowsOf(string $body): array
{
    $handle = fopen('php://memory', 'r+');
    fwrite($handle, substr($body, 3));
    rewind($handle);
    $rows = [];
    while (($row = fgetcsv($handle, null, ';', '"', '')) !== false) {
        $rows[] = $row;
    }

    return $rows;
}

function reportShift(User $user, int $float = 100_000): Shift
{
    test()->actingAs($user)->post('/shifts', ['opening_float' => $float, 'client_uuid' => (string) Str::uuid()]);

    return Shift::query()->where('user_id', $user->id)->whereIn('status', ['OPEN', 'COUNTED'])->sole();
}

/** Counts the cash of the user's open shift exactly, which ends its blind count (BR-09). */
function reportCount(User $user): void
{
    $shift = Shift::query()->where('user_id', $user->id)->where('status', 'OPEN')->sole();
    test()->actingAs($user)->postJson("/shifts/{$shift->id}/count", [
        'client_uuid' => (string) Str::uuid(), 'counted_cash' => ShiftCash::totals($shift->id)['expected_cash'],
    ])->assertOk()->assertJson(['difference' => 0]);
}

/**
 * The fixed dataset: yesterday 10:00 one sale of 18.000 and 20:00 one of 5.000; today (15:00 WIB)
 * three sales (10.000 cash, 18.000 QRIS, 7.000 cash), one void (5.000) and a return of one pulpen
 * (5.000 cash, restocked), all in Andi's shift, which stays OPEN; Rina's shift closed today 10.000 short.
 */
function reportDataset(): void
{
    atWib('2026-12-04 08:00');
    DB::transaction(fn () => Receiving::post(test()->admin, test()->outlet, [
        ['product_id' => test()->pulpen->id, 'entered_qty_milli' => 50_000, 'unit_cost' => 2_000],
        ['product_id' => test()->buku->id, 'entered_qty_milli' => 4_000, 'unit_cost' => 6_000],
    ]));
    reportShift(test()->admin, 0);
    atWib('2026-12-04 10:00');
    reportSale(test()->admin, [[test()->buku, 1]], test()->cash);
    atWib('2026-12-04 20:00');
    reportSale(test()->admin, [[test()->pulpen, 1]], test()->cash);

    atWib('2026-12-05 09:00');
    $s1 = reportSale(test()->admin, [[test()->pulpen, 2]], test()->cash);
    reportSale(test()->admin, [[test()->buku, 1]], test()->qris);
    reportSale(test()->admin, [[test()->jasa, 4], [test()->pulpen, 1]], test()->cash);
    $s4 = reportSale(test()->admin, [[test()->pulpen, 1]], test()->cash);
    test()->actingAs(test()->admin)->postJson("/sales/$s4/void", ['client_uuid' => (string) Str::uuid(), 'reason' => 'salah_input'])->assertOk();
    $line = DB::table('sale_lines as l')->join('sales as s', 's.id', '=', 'l.sale_id')->where('s.number', $s1)->value('l.id');
    test()->actingAs(test()->admin)->postJson("/sales/$s1/returns", [
        'client_uuid' => (string) Str::uuid(), 'reason' => 'salah_barang', 'refund_method_id' => test()->cash,
        'lines' => [['sale_line_id' => $line, 'qty_milli' => 1000, 'restock' => true]],
    ])->assertOk();

    $rina = reportShift(test()->kasir);
    test()->actingAs(test()->kasir)->postJson("/shifts/{$rina->id}/count", ['client_uuid' => (string) Str::uuid(), 'counted_cash' => 90_000])->assertOk();
    test()->actingAs(test()->kasir)->postJson("/shifts/{$rina->id}/close", ['client_uuid' => (string) Str::uuid(), 'note' => 'kurang'])->assertOk();
    atWib('2026-12-05 15:00');
}

describe('FT-RPT-01', function () {
    it('reproduces every BR-30 metric of the fixed dataset', function () {
        reportDataset();
        $this->actingAs($this->owner)->get('/reports')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('reports/index')->where('period', ['from' => '2026-12-05', 'to' => '2026-12-05'])
            ->where('summary', ['gross' => 35_000, 'discount' => 0, 'returns' => 5_000, 'net' => 30_000, 'transactions' => 3, 'average' => 11_667, 'voided' => 1, 'voidedTotal' => 5_000])
            ->where('tabs', ['summary', 'products', 'payments', 'shifts', 'cash', 'returns', 'stock', 'profit']));

        // BR-09: the day's payments are all in a shift nobody has counted yet; after the count they show.
        $this->actingAs($this->owner)->get('/reports?tab=payments')->assertInertia(fn (Assert $p) => $p
            ->where('report.methods', [])->where('report.total', 0)->where('report.uncounted', 1));
        $this->actingAs($this->owner)->get('/reports?tab=products')->assertInertia(fn (Assert $p) => $p
            ->where('report.products.0.name', 'Buku tulis')->where('report.products.0.amount', 18_000)
            ->where('report.products.1.name', 'Pulpen')->where('report.products.1.qtyMilli', 2_000)->where('report.products.1.amount', 10_000)
            ->where('report.products.2.qtyMilli', 4_000)
            ->where('report.categories', [['category' => 'Buku', 'amount' => 18_000], ['category' => 'ATK', 'amount' => 10_000], ['category' => 'Tanpa kategori', 'amount' => 2_000]]));
        $this->actingAs($this->owner)->get('/reports?tab=profit')->assertInertia(fn (Assert $p) => $p
            ->where('report.costing', ['cost' => 10_000, 'profit' => 20_000, 'missingLines' => 0, 'missingProducts' => 0]));
        $this->actingAs($this->owner)->get('/reports?tab=returns')->assertInertia(fn (Assert $p) => $p
            ->has('report.returns', 1)->where('report.returns.0.amount', 5_000)->has('report.voids', 1)->where('report.voids.0.total', 5_000)
            // KASIR-DEF-008: counts and totals come from the server, over every row.
            ->where('report.returnCount', 1)->where('report.returnTotal', 5_000)->where('report.voidCount', 1)->where('report.voidTotal', 5_000));
        $this->actingAs($this->owner)->get('/reports?tab=shifts')->assertInertia(fn (Assert $p) => $p
            ->has('report.shifts', 2)->where('report.shifts.0.status', 'OPEN')->where('report.shifts.0.sales', 5)
            ->where('report.shifts.1.status', 'CLOSED')->where('report.shifts.1.difference', -10_000)->where('report.count', 2));
        $shifts = $this->actingAs($this->owner)->get('/reports?tab=shifts')->viewData('page')['props']['report'];
        expect($shifts['sales'])->toBe(array_sum(array_column($shifts['shifts'], 'sales')))->and($shifts['total'])->toBe(array_sum(array_column($shifts['shifts'], 'total')))->and($shifts['uncounted'])->toBe(1);
        reportCount($this->admin);
        $this->actingAs($this->owner)->get('/reports?tab=payments')->assertInertia(fn (Assert $p) => $p
            ->where('report.methods', [['method' => 'Tunai', 'kind' => 'cash', 'amount' => 12_000], ['method' => 'QRIS', 'kind' => 'noncash', 'amount' => 18_000]])
            ->where('report.total', 30_000)->where('report.uncounted', 0));
        $this->actingAs($this->owner)->get('/reports?tab=stock')->assertInertia(fn (Assert $p) => $p
            ->where('report.low', 1)->where('report.items.0.name', 'Buku tulis')->where('report.items.0.qtyMilli', 2_000)->where('report.totalValue', 12_000 + 94_000));
    });

    it('uses WIB dates for the period boundaries', function () {
        reportDataset();
        // 2026-12-04 20:00 WIB is 13:00 UTC: it belongs to the 4th, never to the 5th.
        $this->actingAs($this->owner)->get('/reports?from=2026-12-04&to=2026-12-04')->assertInertia(fn (Assert $p) => $p
            ->where('summary.gross', 23_000)->where('summary.transactions', 2));
        $this->actingAs($this->owner)->get('/reports?tab=summary&from=2026-12-04&to=2026-12-05')->assertInertia(fn (Assert $p) => $p
            ->where('summary.net', 53_000)->where('report.days', [['date' => '2026-12-04', 'net' => 23_000], ['date' => '2026-12-05', 'net' => 30_000]]));
        $this->actingAs($this->owner)->get('/reports?from=2025-01-01&to=2026-12-05')->assertSessionHasErrors(['to' => 'Rentang tanggal paling lama 366 hari.']);
    });

    it('shows cost, profit and stock values only with the flag and reports.costing', function () {
        reportDataset();
        $this->actingAs($this->admin)->get('/reports?tab=profit')->assertForbidden();
        $this->actingAs($this->admin)->get('/reports?tab=stock')->assertInertia(fn (Assert $p) => $p
            ->where('report.totalValue', null)->where('report.items.0.value', null)->where('tabs', ['summary', 'products', 'payments', 'shifts', 'cash', 'returns', 'stock']));
        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('costing.profit', 20_000));

        config(['kasir.flags.KASIR_COSTING' => 'off']);
        $this->actingAs($this->owner)->get('/reports?tab=profit')->assertForbidden();
        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('costing', null));
        $this->actingAs($this->kasir)->get('/reports')->assertForbidden();
        $this->actingAs($this->kasir)->get('/dashboard')->assertForbidden();
    });
    it('counts every tracked product beyond the list limit and says the list is cut (KASIR-DEF-008)', function () {
        reportManyProducts(1_100);
        $this->actingAs($this->owner)->get('/reports?tab=stock')->assertOk()->assertInertia(fn (Assert $p) => $p
            // 1.100 stocked products and Pulpen and Buku tulis without stock; 400 of them (and Buku tulis) are low.
            ->where('report.tracked', 1_102)->where('report.low', 401)->has('report.items', 1_000)
            ->where('report.more', ['items' => 1_102])
            ->where('report.totalValue', 1_100 * 2_000));
    });

    it('exports every tracked product to CSV (KASIR-DEF-008)', function () {
        reportManyProducts(1_100);
        $csv = csvRowsOf($this->actingAs($this->owner)->get('/reports/export?tab=stock')->streamedContent());
        $codes = collect($csv)->slice(5)->takeWhile(fn ($r) => $r[0] !== 'Produk terlacak')->pluck(0);
        expect($codes)->toHaveCount(1_102)->and($codes->unique())->toHaveCount(1_102)
            ->and($csv)->toContain(['Produk terlacak', '1102'])->toContain(['Stok menipis', '401'])->toContain(['Nilai stok (Rp)', '2200000']);
    });

    it('cuts every other list of the screen with its full count, and exports them whole (KASIR-DEF-008)', function () {
        $shift = reportShift($this->kasir);
        DB::table('cash_movements')->insert(array_map(fn ($i) => ['outlet_id' => $this->outlet->id, 'shift_id' => $shift->id, 'user_id' => $this->kasir->id, 'direction' => 'in',
            'amount' => 1_000, 'reason' => 'tambah_modal', 'note' => "Catatan $i"], range(1, 520)));
        reportCount($this->kasir);
        $this->actingAs($this->owner)->get('/reports?tab=cash')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->has('report.movements', 500)->where('report.more', ['movements' => 520])->where('report.count', 520));
        $this->actingAs($this->owner)->get('/reports?tab=returns')->assertOk()->assertInertia(fn (Assert $p) => $p->where('report.more', []));
        $csv = csvRowsOf($this->actingAs($this->owner)->get('/reports/export?tab=cash')->streamedContent());
        expect(collect($csv)->filter(fn ($r) => collect($r)->contains(fn ($c) => str_starts_with($c, 'Catatan ')))->count())->toBe(520);
    });

    it('shows inactive products with a balance in the stock value (KASIR-GAP-014)', function () {
        reportDataset();
        // Balances left behind by earlier data: an inactive product and an untracked one still hold stock.
        DB::table('products')->where('id', $this->buku->id)->update(['is_active' => false]);
        $kotak = Product::factory()->create(['name' => 'Kotak pensil', 'price' => 9_000, 'unit_id' => $this->pulpen->unit_id]);
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $kotak->id, 'entered_qty_milli' => 3_000, 'unit_cost' => 4_000]]));
        DB::table('products')->where('id', $kotak->id)->update(['track_stock' => false]);

        $report = $this->actingAs($this->owner)->get('/reports?tab=stock')->viewData('page')['props']['report'];
        $all = (int) DB::table('stock_balances')->where('outlet_id', $this->outlet->id)->sum('value');
        expect($report['totalValue'] + $report['excludedValue'])->toBe($all)
            ->and($report['excludedValue'])->toBe(12_000 + 12_000) // Buku tulis 2 × 6.000, Kotak pensil 3 × 4.000
            ->and(collect($report['items'])->pluck('name')->all())->toBe(['Pulpen'])
            ->and($report['excluded'])->toBe([
                ['productId' => $this->buku->id, 'code' => $this->buku->code, 'name' => 'Buku tulis', 'unit' => 'pcs', 'qtyMilli' => 2_000, 'reason' => 'inactive', 'value' => 12_000],
                ['productId' => $kotak->id, 'code' => $kotak->code, 'name' => 'Kotak pensil', 'unit' => 'pcs', 'qtyMilli' => 3_000, 'reason' => 'untracked', 'value' => 12_000],
            ]);

        $csv = csvRowsOf($this->actingAs($this->owner)->get('/reports/export?tab=stock')->streamedContent());
        expect($csv)->toContain(['Kode', 'Produk nonaktif atau tidak dilacak', 'Satuan', 'Stok', 'Keterangan', 'Nilai (Rp)'])
            ->toContain([$this->buku->code, 'Buku tulis', 'pcs', '2', 'Nonaktif', '12000'])
            ->toContain(['Nilai di luar nilai stok (Rp)', '24000']);

        // Without costing the list stays, with no values.
        $admin = $this->actingAs($this->admin)->get('/reports?tab=stock')->viewData('page')['props']['report'];
        expect($admin['excludedValue'])->toBeNull()->and(array_column($admin['excluded'], 'value'))->toBe([null, null]);
    });

    it('keeps the expected cash of every open shift blind until it is counted (BR-09)', function () {
        reportDataset();
        $expected = 18_000 + 5_000 + 10_000 + 7_000 - 5_000;
        $rina = Shift::query()->where('user_id', $this->kasir->id)->sole()->id;
        $shown = function (User $viewer) use ($rina): array {
            $rows = $this->actingAs($viewer)->get('/reports?tab=shifts')->viewData('page')['props']['report']['shifts'];

            return [collect($rows)->first(fn ($r) => $r['id'] !== $rina)['expectedCash'], $this->actingAs($viewer)->get('/dashboard')->viewData('page')['props']['openShifts'][0]['expectedCash']];
        };

        expect($shown($this->owner))->toBe([null, null])->and($shown($this->admin))->toBe([null, null]);
        reportCount($this->admin);
        expect($shown($this->owner))->toBe([$expected, $expected])->and($shown($this->admin))->toBe([$expected, $expected]);
    });

    it('leaves a shift that is not counted out of payments and cash movements, on Beranda, on screen and in the CSV (BR-09)', function () {
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 50_000, 'unit_cost' => 2_000]]));
        atWib('2026-12-05 09:00');
        reportShift($this->admin);
        reportShift($this->kasir);
        $sold = reportSale($this->kasir, [[$this->pulpen, 4]], $this->cash); // 20.000 in Rina's shift
        reportSale($this->kasir, [[$this->pulpen, 1]], $this->qris); // 5.000
        reportSale($this->admin, [[$this->pulpen, 3]], $this->cash); // 15.000 in Andi's shift
        // Andi pays the refund of a sale of Rina: 5.000 out of Andi's drawer.
        $line = DB::table('sale_lines as l')->join('sales as s', 's.id', '=', 'l.sale_id')->where('s.number', $sold)->value('l.id');
        $this->actingAs($this->admin)->postJson("/sales/$sold/returns", ['client_uuid' => (string) Str::uuid(), 'reason' => 'salah_barang',
            'refund_method_id' => $this->cash, 'lines' => [['sale_line_id' => $line, 'qty_milli' => 1000, 'restock' => true]]])->assertOk();
        foreach ([[$this->kasir, 7_000], [$this->admin, 3_000]] as [$user, $amount]) {
            $shift = Shift::query()->where('user_id', $user->id)->sole();
            $this->actingAs($user)->postJson("/shifts/{$shift->id}/cash-movements", ['client_uuid' => (string) Str::uuid(), 'direction' => 'in', 'amount' => $amount, 'reason' => 'tambah_modal'])->assertOk();
        }

        // What each viewer gets: payments and the shifts left out, in Laporan, on Beranda and in the files.
        $see = function (User $viewer): array {
            $payments = $this->actingAs($viewer)->get('/reports?tab=payments')->assertOk()->viewData('page')['props'];
            $cash = $this->actingAs($viewer)->get('/reports?tab=cash')->assertOk()->viewData('page')['props']['report'];
            $files = csvRowsOf($this->actingAs($viewer)->get('/reports/export?tab=payments')->assertOk()->streamedContent());
            $cashFile = csvRowsOf($this->actingAs($viewer)->get('/reports/export?tab=cash')->assertOk()->streamedContent());
            $note = fn (array $rows) => collect($rows)->flatten()->filter(fn ($c) => str_starts_with((string) $c, 'Belum termasuk'))->values()->all();

            return ['net' => $payments['summary']['net'], 'methods' => array_column($payments['report']['methods'], 'amount', 'method'), 'total' => $payments['report']['total'],
                'uncounted' => $payments['report']['uncounted'], 'fileTotal' => (int) collect($files)->firstWhere(0, 'Total')[2], 'note' => $note($files),
                'cash' => [$cash['totalIn'], count($cash['movements']), $cash['uncounted']], 'cashNote' => $note($cashFile)];
        };
        $mix = fn () => $this->actingAs($this->owner)->get('/dashboard')->assertOk()->viewData('page')['props']['mix'];

        foreach ([$this->owner, $this->admin] as $viewer) {
            expect($see($viewer))->toBe(['net' => 35_000, 'methods' => [], 'total' => 0, 'uncounted' => 2, 'fileTotal' => 0,
                'note' => ['Belum termasuk 2 shift yang belum dihitung'], 'cash' => [0, 0, 2], 'cashNote' => ['Belum termasuk 2 shift yang belum dihitung']]);
        }
        expect($mix()['payments'])->toBe([])->and($mix()['uncounted'])->toBe(2)->and(collect($mix()['categories'])->sum('amount'))->toBe(35_000);

        // Rina counted: her sales show, the refund paid by Andi's shift does not yet.
        reportCount($this->kasir);
        expect($see($this->owner))->toBe(['net' => 35_000, 'methods' => ['Tunai' => 20_000, 'QRIS' => 5_000], 'total' => 25_000, 'uncounted' => 1, 'fileTotal' => 25_000,
            'note' => ['Belum termasuk 1 shift yang belum dihitung'], 'cash' => [7_000, 1, 1], 'cashNote' => ['Belum termasuk 1 shift yang belum dihitung']])
            ->and(array_column($mix()['payments'], 'amount'))->toBe([20_000, 5_000])->and($mix()['uncounted'])->toBe(1);

        // Every shift counted: the methods add up to net sales again, without a note.
        reportCount($this->admin);
        expect($see($this->owner))->toBe(['net' => 35_000, 'methods' => ['Tunai' => 30_000, 'QRIS' => 5_000], 'total' => 35_000, 'uncounted' => 0, 'fileTotal' => 35_000,
            'note' => [], 'cash' => [10_000, 2, 0], 'cashNote' => []])->and($mix()['uncounted'])->toBe(0);

        // A shift that goes back to selling is left out again.
        $rina = Shift::query()->where('user_id', $this->kasir->id)->sole();
        $this->actingAs($this->kasir)->postJson("/shifts/{$rina->id}/resume", ['client_uuid' => (string) Str::uuid()])->assertOk();
        expect($see($this->owner))->toMatchArray(['total' => 10_000, 'uncounted' => 1, 'cash' => [3_000, 1, 1]]);
    });
});

describe('FT-RPT-02', function () {
    it('equals the reports for today, 7 days and 30 days, with breakdowns adding up to net sales', function (bool $counted) {
        reportDataset();
        if ($counted) {
            reportCount($this->admin);
        }
        foreach (['today' => '2026-12-05', '7d' => '2026-11-29', '30d' => '2026-11-06'] as $period => $from) {
            $report = $this->actingAs($this->owner)->get("/reports?from=$from&to=2026-12-05")->viewData('page')['props']['summary'];
            // Metode bayar adds up to net sales minus the net sales of the shifts not counted yet (BR-09).
            $open = fn (string $table, string $amount) => (int) DB::table("$table as t")->join('shifts as h', 'h.id', '=', 't.shift_id')->where('h.status', 'OPEN')
                ->whereBetween('t.business_date', [$from, '2026-12-05'])->when($table === 'sales', fn ($q) => $q->where('t.status', 'COMPLETED'))->sum("t.$amount");
            $blind = $open('sales', 'grand_total') - $open('sale_returns', 'refund_amount');
            expect($blind)->toBe($counted ? 0 : $report['net']); // every sale of the dataset is in Andi's shift
            $this->actingAs($this->owner)->get("/dashboard?period=$period")->assertOk()->assertInertia(fn (Assert $p) => $p
                ->component('dashboard')->where('composition', 'executive')->where('period.from', $from)
                ->where('kpis.net.value', $report['net'])->where('kpis.transactions.value', $report['transactions'])->where('kpis.average.value', $report['average'])
                ->where('mix.payments', fn ($rows) => collect($rows)->sum('amount') === $report['net'] - $blind)->where('mix.uncounted', $counted ? 0 : 1)
                ->where('mix.categories', fn ($rows) => collect($rows)->sum('amount') === $report['net']));
        }
    })->with(['the shift still open' => false, 'every shift counted' => true]);

    it('compares today with yesterday up to the same time and lists attention items that match their lists', function () {
        reportDataset();
        $page = $this->actingAs($this->owner)->get('/dashboard')->assertOk()->viewData('page')['props'];
        // Yesterday up to 15:00 holds only the 10:00 sale of 18.000; the 20:00 one stays out.
        expect($page['kpis']['net'])->toBe(['value' => 30_000, 'baseline' => 18_000])
            ->and($page['kpis']['transactions'])->toBe(['value' => 3, 'baseline' => 1])
            ->and($page['kpis']['cash'])->toBe(['value' => -10_000, 'baseline' => null, 'closed' => 1, 'first' => -10_000, 'recounted' => 0])
            ->and($page['trend']['unit'])->toBe('hour')->and($page['trend']['points'][9]['value'])->toBe(30_000)
            ->and($page['trend']['points'][20]['baseline'])->toBe(5_000)->and($page['trend']['points'][15]['final'])->toBeFalse()
            ->and($page['top'][0]['name'])->toBe('Buku tulis')->and($page['recent'])->toHaveCount(5)
            ->and($page['openShifts'])->toHaveCount(1)->and($page['openShifts'][0]['expectedCash'])->toBeNull(); // blind until counted (BR-09)

        $items = collect($page['attention'])->keyBy('id');
        // A fresh install also carries the backup warnings (HOME-ATTN-BACKUP, most serious first).
        expect($items->keys()->all())->toBe(['HOME-ATTN-BACKUP', 'HOME-ATTN-CASH', 'HOME-ATTN-VOIDS', 'HOME-ATTN-LOW', 'HOME-ATTN-NOPIN'])
            ->and($items['HOME-ATTN-CASH']['route'])->toBe('shifts.show')
            ->and($items['HOME-ATTN-VOIDS']['count'])->toBe(1);
        $low = $this->actingAs($this->owner)->getJson('/stock?filter=low')->json('total');
        expect($items['HOME-ATTN-LOW']['count'])->toBe($low);
    });

    it('shows the empty state data for a period without sales and keeps the query count flat', function () {
        atWib('2026-12-05 15:00');
        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('summary.transactions', 0)->where('kpis.net', ['value' => 0, 'baseline' => null])->where('top', [])
            ->where('attention', fn ($items) => collect($items)->pluck('id')->all() === ['HOME-ATTN-BACKUP', 'HOME-ATTN-LOW', 'HOME-ATTN-NOPIN'])); // no backup yet; Buku tulis: 0 of minimum 5; the owner and the admin have no PIN yet

        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 99_000, 'unit_cost' => 2_000]]));
        reportShift($this->admin, 0);
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->owner)->get('/dashboard')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        reportSale($this->admin, [[$this->pulpen, 1]], $this->cash);
        $few = $queries();
        foreach (range(1, 12) as $i) {
            reportSale($this->admin, [[$this->pulpen, 1]], $i % 2 ? $this->cash : $this->qris);
        }
        expect($queries())->toBe($few);
    });

    it('gives Admin Operasional the operational composition with work queues that match their lists', function () {
        reportDataset();
        atWib('2026-12-05 08:00');
        $count = $this->actingAs($this->admin)->postJson('/stock/counts', ['client_uuid' => (string) Str::uuid()])->json('document_id');
        Product::factory()->create(['price' => 0, 'unit_id' => $this->pulpen->unit_id]);
        atWib('2026-12-05 15:00');

        $page = $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('dashboard')->where('composition', 'operational')->missing('kpis')->missing('trend')->missing('mix'))->viewData('page')['props'];
        $queues = collect($page['queues'])->keyBy('id');
        expect($queues->keys()->all())->toBe(['HOME-ATTN-COUNT', 'HOME-ATTN-LOW', 'HOME-ATTN-UNPRICED', 'HOME-OPS-NOPHOTO', 'HOME-ATTN-CASH', 'HOME-ATTN-VOIDS'])
            ->and($queues['HOME-ATTN-COUNT']['params'])->toBe(['count' => $count])
            ->and($page['documents'])->toHaveCount(1);

        foreach (['HOME-ATTN-UNPRICED', 'HOME-OPS-NOPHOTO'] as $id) {
            $total = $this->actingAs($this->admin)->getJson('/products?'.http_build_query($queues[$id]['params']))->json('total');
            expect($queues[$id]['count'])->toBe($total, $id);
        }
    });
});

describe('FT-RPT-01 CSV export (RPT-EXPORT, CAP-52)', function () {
    /** @return list<list<string>> the parsed rows of a downloaded file, the BOM removed */
    function csvRows(string $body): array
    {
        expect(str_starts_with($body, "\xEF\xBB\xBF"))->toBeTrue('UTF-8 BOM');
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, substr($body, 3));
        rewind($handle);
        $rows = [];
        while (($row = fgetcsv($handle, null, ';', '"', '')) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    it('downloads the screen as UTF-8 CSV with BOM and semicolons, totals equal the screen', function () {
        reportDataset();
        reportCount($this->admin);
        $res = $this->actingAs($this->owner)->get('/reports/export?tab=payments')->assertOk();
        expect($res->headers->get('Content-Type'))->toContain('text/csv')->toContain('charset=UTF-8')
            ->and($res->headers->get('Content-Disposition'))->toContain('laporan-payments-2026-12-05_2026-12-05.csv');
        $body = $res->streamedContent();
        expect($body)->toContain("Metode pembayaran;Jenis;Jumlah setelah retur (Rp)\r\n")->toContain("Tunai;Tunai;12000\r\n")->toContain("QRIS;Non-tunai;18000\r\n")->toContain("Total;;30000\r\n");
        $rows = csvRows($body);
        expect($rows[0])->toBe(['Laporan', 'Pembayaran'])->and($rows[1])->toBe(['Periode', '2026-12-05', '2026-12-05'])->and($rows[2])->toBe(['Outlet', 'Latansa Satu']);

        $summary = csvRows($this->actingAs($this->owner)->get('/reports/export?tab=summary&from=2026-12-04&to=2026-12-05')->streamedContent());
        expect($summary)->toContain(['Penjualan bersih (Rp)', '53000'])->toContain(['2026-12-04', '23000'])->toContain(['Total', '53000']);

        $products = csvRows($this->actingAs($this->owner)->get('/reports/export?tab=products')->streamedContent());
        expect($products[4])->toBe(['Kode', 'Produk', 'Satuan', 'Terjual', 'Penjualan bersih (Rp)'])->and($products)->toContain(['Total', '', '', '', '30000']);
        $returns = csvRows($this->actingAs($this->owner)->get('/reports/export?tab=returns')->streamedContent());
        expect($returns)->toContain(['Total retur', '', '', '', '', '', '5000'])->toContain(['Total dibatalkan', '', '', '', '5000']);
        $stock = csvRows($this->actingAs($this->owner)->get('/reports/export?tab=stock')->streamedContent());
        expect($stock)->toContain(['Nilai stok (Rp)', '106000'])->toContain(['Stok menipis', '1']);
        $profit = csvRows($this->actingAs($this->owner)->get('/reports/export?tab=profit')->streamedContent());
        expect($profit)->toContain(['Total', '', '', '', '30000', '10000', '20000', '']);
        $shifts = csvRows($this->actingAs($this->owner)->get('/reports/export?tab=shifts')->streamedContent());
        expect($shifts[4])->toBe(['Shift', 'Kasir', 'Status', 'Buka (WIB)', 'Tutup (WIB)', 'Transaksi', 'Penjualan (Rp)', 'Kas seharusnya (Rp)', 'Kas dihitung (Rp)', 'Selisih (Rp)', 'Selisih hitungan pertama (Rp)']);
    });

    it('sums the cash movements per reason as the shifts do and exports exactly the screen (KASIR-GAP-005)', function () {
        $move = fn (User $u, Shift $h, string $dir, int $amount, string $reason, ?string $note = null) => $this->actingAs($u)
            ->postJson("/shifts/{$h->id}/cash-movements", ['client_uuid' => (string) Str::uuid(), 'direction' => $dir, 'amount' => $amount, 'reason' => $reason, 'note' => $note])->assertOk();

        atWib('2026-12-05 09:00');
        $rina = reportShift($this->kasir);
        $move($this->kasir, $rina, 'in', 50_000, 'tambah_modal');
        $move($this->kasir, $rina, 'out', 20_000, 'beli_keperluan', 'Lakban');
        $move($this->kasir, $rina, 'out', 30_000, 'setor_owner');
        $move($this->kasir, $rina, 'out', 5_000, 'lainnya', '=SUM(A1)');
        $andi = reportShift($this->admin);
        $move($this->admin, $andi, 'in', 10_000, 'lainnya', 'Kembalian; titipan');
        $this->actingAs($this->kasir)->postJson("/shifts/{$rina->id}/count", ['client_uuid' => (string) Str::uuid(), 'counted_cash' => 95_000])->assertOk()->assertJson(['difference' => 0]);
        $this->actingAs($this->kasir)->postJson("/shifts/{$rina->id}/close", ['client_uuid' => (string) Str::uuid()])->assertOk();
        atWib('2026-12-06 10:00');
        $rina2 = reportShift($this->kasir);
        $move($this->kasir, $rina2, 'in', 7_000, 'tambah_modal');
        reportCount($this->admin);
        reportCount($this->kasir);

        $report = $this->actingAs($this->owner)->get('/reports?tab=cash&from=2026-12-05&to=2026-12-06')->viewData('page')['props']['report'];

        // Σ per reason and direction equals Σ cash in and cash out of the shifts of the period (BR-09).
        $shiftIn = $shiftOut = 0;
        foreach ([$rina, $andi, $rina2] as $h) {
            $t = ShiftCash::totals($h->id);
            [$shiftIn, $shiftOut] = [$shiftIn + $t['cash_in'], $shiftOut + $t['cash_out']];
        }
        expect($report['totalIn'])->toBe($shiftIn)->toBe(67_000)->and($report['totalOut'])->toBe($shiftOut)->toBe(55_000)
            ->and($rina->fresh()->cash_in)->toBe(50_000)->and($rina->fresh()->cash_out)->toBe(55_000)
            ->and(collect($report['reasons'])->where('direction', 'in')->sum('amount'))->toBe($shiftIn)
            ->and(collect($report['reasons'])->where('direction', 'out')->sum('amount'))->toBe($shiftOut)
            ->and(collect($report['days'])->sum('amount'))->toBe($shiftIn + $shiftOut)
            ->and($report['count'])->toBe(6)->and($report['movements'])->toHaveCount(6);
        expect($report['reasons'])->toBe([
            ['direction' => 'in', 'reason' => 'tambah_modal', 'count' => 2, 'amount' => 57_000],
            ['direction' => 'in', 'reason' => 'lainnya', 'count' => 1, 'amount' => 10_000],
            ['direction' => 'out', 'reason' => 'setor_owner', 'count' => 1, 'amount' => 30_000],
            ['direction' => 'out', 'reason' => 'beli_keperluan', 'count' => 1, 'amount' => 20_000],
            ['direction' => 'out', 'reason' => 'lainnya', 'count' => 1, 'amount' => 5_000],
        ]);
        expect($report['days'][0])->toBe(['date' => '2026-12-05', 'direction' => 'in', 'reason' => 'tambah_modal', 'count' => 1, 'amount' => 50_000])
            ->and(end($report['days']))->toBe(['date' => '2026-12-06', 'direction' => 'in', 'reason' => 'tambah_modal', 'count' => 1, 'amount' => 7_000])
            ->and($report['movements'][0])->toMatchArray(['shift' => $rina2->id, 'date' => '2026-12-06', 'amount' => 7_000, 'user' => 'Rina']);

        // CSV = screen: every figure and note of the screen, in the same order, notes guarded against formulas.
        $rows = csvRows($this->actingAs($this->owner)->get('/reports/export?tab=cash&from=2026-12-05&to=2026-12-06')->assertOk()->streamedContent());
        expect($rows[0])->toBe(['Laporan', 'Kas masuk/keluar'])->and($rows[4])->toBe(['Arah', 'Alasan', 'Jumlah catatan', 'Total (Rp)'])
            ->and(array_slice($rows, 5, 5))->toBe([
                ['Kas masuk', 'Tambah modal', '2', '57000'], ['Kas masuk', 'Lainnya', '1', '10000'],
                ['Kas keluar', 'Setor ke Owner', '1', '30000'], ['Kas keluar', 'Beli keperluan toko', '1', '20000'], ['Kas keluar', 'Lainnya', '1', '5000'],
            ])
            ->and($rows)->toContain(['Total kas masuk', '', '', '67000'])->toContain(['Total kas keluar', '', '', '55000'])
            ->toContain(['2026-12-06', 'Kas masuk', 'Tambah modal', '1', '7000']);
        $listed = array_values(array_filter($rows, fn ($r) => count($r) === 8 && $r[0] !== 'Waktu (WIB)'));
        expect(array_map(fn ($r) => (int) $r[7], $listed))->toBe(array_column($report['movements'], 'amount'))
            ->and(array_column($listed, 6))->toContain("'=SUM(A1)")->toContain('Kembalian; titipan')->toContain('Lakban');
        $days = array_values(array_filter($rows, fn ($r) => count($r) === 5 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $r[0]) === 1));
        expect(array_map(fn ($r) => (int) $r[4], $days))->toBe(array_column($report['days'], 'amount'));

        // reports.view only, like every tab.
        $this->actingAs($this->kasir)->get('/reports?tab=cash')->assertForbidden();
        $this->actingAs($this->kasir)->get('/reports/export?tab=cash')->assertForbidden();
    });

    it('applies the validation, the costing rule and the permission of the screen', function () {
        reportDataset();
        $this->actingAs($this->admin)->get('/reports/export?tab=profit')->assertForbidden();
        $this->actingAs($this->admin)->get('/reports/export?tab=stock')->assertOk();
        $this->actingAs($this->kasir)->get('/reports/export')->assertForbidden();
        $this->actingAs($this->owner)->get('/reports/export?tab=nope')->assertSessionHasErrors('tab');
        $this->actingAs($this->owner)->get('/reports/export?from=2025-01-01&to=2026-12-05')->assertSessionHasErrors(['to' => 'Rentang tanggal paling lama 366 hari.']);
        expect(csvRows($this->actingAs($this->admin)->get('/reports/export?tab=stock')->streamedContent())[4])->toBe(['Kode', 'Produk', 'Satuan', 'Stok', 'Minimum', 'Status']);
    });

    it('requires sign-in', function () {
        $this->get('/reports/export')->assertRedirect('/login');
    });

    it('never includes another outlet (R1)', function () {
        reportDataset();
        $other = Outlet::factory()->create(['code' => 'LTS2', 'name' => 'Latansa Dua']);
        $manager = userWithRole('admin', [$other], ['name' => 'Admin Dua']);
        $rows = csvRows($this->actingAs($manager)->get('/reports/export?tab=payments')->streamedContent());
        expect($rows[2])->toBe(['Outlet', 'Latansa Dua'])->and($rows)->toContain(['Total', '', '0']);
    });

    it('prefixes text cells starting with = + - @ but leaves numbers raw, and quotes separators', function () {
        reportDataset();
        $this->pulpen->update(['name' => '=HYPERLINK("x";"y")']);
        $this->buku->update(['name' => '-1+2; "baru"']);
        $this->jasa->update(['name' => '@SUM(1)']);
        $body = $this->actingAs($this->owner)->get('/reports/export?tab=products')->streamedContent();
        expect($body)->toContain("'=HYPERLINK")->toContain("'-1+2")->toContain("'@SUM(1)")->not->toContain(';=HYPERLINK');
        $rows = csvRows($body);
        $names = array_column(array_slice($rows, 5), 1);
        expect($names)->toContain('\'=HYPERLINK("x";"y")')->toContain('\'-1+2; "baru"');
        // A negative figure stays a number: shift difference.
        $shifts = $this->actingAs($this->owner)->get('/reports/export?tab=shifts')->streamedContent();
        expect($shifts)->toContain(';-10000')->not->toContain("'-10000");
    });
});

describe('HOME-SETUP and HOME-ATTN-NOPIN (CAP-49)', function () {
    it('builds the setup checklist from real data, only with the steps the role can do', function () {
        $page = fn ($user) => $this->actingAs($user)->get('/dashboard')->assertOk()->viewData('page')['props']['setup'];
        $keys = fn (array $items) => array_column($items, 'key');
        $done = fn (array $items) => array_column($items, 'done', 'key');

        $owner = $page($this->owner);
        expect($keys($owner))->toBe(['outlet', 'users', 'products', 'stock', 'device'])
            ->and($done($owner))->toBe(['outlet' => false, 'users' => true, 'products' => true, 'stock' => false, 'device' => null])
            ->and($owner[0]['href'])->toBe('/admin/outlet')->and($owner[4]['href'])->toBe('/settings/device');

        $this->outlet->update(['address' => 'Jl. Malioboro 1']);
        atWib('2026-12-05 09:00');
        DB::transaction(fn () => Receiving::post($this->admin, $this->outlet, [['product_id' => $this->pulpen->id, 'entered_qty_milli' => 5_000, 'unit_cost' => 2_000]]));
        $this->kasir->update(['is_active' => false]);
        $this->pulpen->update(['price' => 0]);
        $this->buku->update(['price' => 0]);
        $this->jasa->update(['price' => 0]);
        $after = $page($this->owner);
        expect($done($after))->toBe(['outlet' => true, 'users' => false, 'products' => false, 'stock' => true, 'device' => null]);

        $admin = $page($this->admin);
        expect($keys($admin))->toBe(['products', 'stock', 'device']);
    });

    it('lists approvers without a PIN for the Owner only and opens the filtered users list', function () {
        $attention = fn ($user) => collect($this->actingAs($user)->get('/dashboard')->viewData('page')['props'][$user->role === 'owner' ? 'attention' : 'queues'])->firstWhere('id', 'HOME-ATTN-NOPIN');
        expect($attention($this->admin))->toBeNull();
        $item = $attention($this->owner);
        expect($item)->toMatchArray(['id' => 'HOME-ATTN-NOPIN', 'count' => 2, 'route' => 'admin.users.index', 'params' => ['nopin' => 1]]);

        $this->admin->forceFill(['pin_hash' => Hash::make('246810')])->save();
        $this->owner->forceFill(['pin_hash' => Hash::make('246810')])->save();
        expect($attention($this->owner))->toBeNull();
        $this->admin->forceFill(['pin_hash' => null, 'is_active' => false])->save(); // inactive approvers are not counted
        expect($attention($this->owner))->toBeNull();
    });
});

describe('FT-RPT-03 periods and stock health (VS16-B)', function () {
    it('equals the reports for every preset and a custom range, and states its comparison period', function () {
        reportDataset();
        reportCount($this->admin);
        foreach ([...DateRange::PRESETS, 'custom'] as $key) {
            $query = $key === 'custom' ? 'period=custom&from=2026-12-01&to=2026-12-05' : "period=$key";
            $props = $this->actingAs($this->owner)->get("/dashboard?$query")->assertOk()->viewData('page')['props'];
            $range = $props['range'];
            $report = $this->actingAs($this->owner)->get("/reports?from={$range['from']}&to={$range['to']}")->viewData('page')['props']['summary'];
            expect($range['key'])->toBe($key)->and($range['error'])->toBeNull()
                ->and($props['period']['from'])->toBe($range['from'])
                ->and($props['kpis']['net']['value'])->toBe($report['net'])
                ->and($props['kpis']['gross']['value'])->toBe($report['gross'])
                ->and($props['kpis']['returns']['value'])->toBe($report['returns'])
                ->and(collect($props['mix']['payments'])->sum('amount'))->toBe($report['net']);
            // The same preset opens Laporan on the same dates.
            if ($key !== 'custom') {
                $this->actingAs($this->owner)->get("/reports?period=$key")->assertInertia(fn (Assert $p) => $p->where('period', ['from' => $range['from'], 'to' => $range['to']]));
            }
        }

        $custom = $this->actingAs($this->owner)->get('/dashboard?period=custom&from=2026-12-01&to=2026-12-05')->viewData('page')['props'];
        expect(array_intersect_key($custom['range'], array_flip(['from', 'to', 'days', 'baselineFrom', 'baselineTo', 'granularity', 'partial', 'query'])))->toBe([
            'from' => '2026-12-01', 'to' => '2026-12-05', 'days' => 5, 'baselineFrom' => '2026-11-26', 'baselineTo' => '2026-11-30',
            'granularity' => 'day', 'partial' => true, 'query' => ['period' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-05'],
        ])
            // 4 December: 18.000 + 5.000; 5 December: 30.000 net. The baseline holds no sale.
            ->and(collect($custom['trend']['points'])->pluck('value', 'label')->all())->toBe(['2026-12-01' => 0, '2026-12-02' => 0, '2026-12-03' => 0, '2026-12-04' => 23_000, '2026-12-05' => 30_000])
            ->and($custom['trend']['points'][4]['final'])->toBeFalse()
            ->and($custom['kpis']['net']['baseline'])->toBeNull();
    });

    it('shows a running year per month, and yesterday per hour with every hour final', function () {
        reportDataset();
        $year = $this->actingAs($this->owner)->get('/dashboard?period=this_year')->viewData('page')['props']['trend'];
        expect($year['unit'])->toBe('month')->and($year['points'])->toHaveCount(12)
            ->and($year['points'][11])->toBe(['label' => '2026-12', 'value' => 53_000, 'baseline' => 0, 'final' => false])
            ->and($year['points'][10]['final'])->toBeTrue();

        $yesterday = $this->actingAs($this->owner)->get('/dashboard?period=yesterday')->viewData('page')['props'];
        expect($yesterday['trend']['unit'])->toBe('hour')
            ->and($yesterday['trend']['points'][10]['value'])->toBe(18_000)
            ->and($yesterday['trend']['points'][23]['final'])->toBeTrue()
            ->and($yesterday['kpis']['net']['value'])->toBe(23_000);
    });

    it('falls back to today with an Indonesian reason for an invalid range', function (string $query, string $field, string $message) {
        atWib('2026-12-05 15:00');
        $range = $this->actingAs($this->owner)->get("/dashboard?$query")->assertOk()->viewData('page')['props']['range'];
        expect($range['key'])->toBe('today')->and($range['error'])->toBe(['field' => $field, 'message' => $message]);
    })->with([
        ['period=custom&from=2026-12-05&to=2026-12-01', 'to', 'Tanggal akhir sebelum tanggal awal.'],
        ['period=custom&from=2025-01-01&to=2026-12-05', 'to', 'Rentang paling lama 366 hari.'],
        ['period=custom&from=2026-12-01&to=2026-12-06', 'to', 'Tanggal akhir tidak boleh melewati hari ini.'],
        ['period=minggu-lalu', 'period', 'Periode tidak dikenal.'],
        ['period=custom&from=2026-12-01', 'to', 'Isi tanggal akhir.'],
        ['period=custom&from=2026-02-30&to=2026-12-05', 'from', 'Tanggal tidak valid. Gunakan format tanggal yang benar.'],
        ['period=custom&from=2019-12-31&to=2020-01-05', 'from', 'Tanggal awal terlalu lama.'],
    ]);

    it('counts stock health with the stock list filters and shows its value only with costing', function () {
        reportDataset();
        config(['kasir.flags.KASIR_COSTING' => 'off']);
        $kopi = Product::factory()->create(['name' => 'Kopi sachet', 'price' => 2_000, 'unit_id' => $this->pulpen->unit_id]); // tracked, never received: empty
        $stock = $this->actingAs($this->owner)->get('/dashboard')->viewData('page')['props']['stock'];
        $list = fn (string $filter) => $this->actingAs($this->owner)->getJson("/stock?filter=$filter")->json('total');
        expect($stock['low'])->toBe($list('low'))
            ->and($stock['empty'])->toBe($list('empty'))
            ->and($stock['negative'])->toBe($list('negative'))
            ->and($stock['empty'])->toBe(1)
            ->and($stock['inStock'])->toBe(['numerator' => 2, 'denominator' => 3])
            ->and($stock['value'])->toBeNull(); // no value without costing
        expect($kopi->id)->toBeInt();

        config(['kasir.flags.KASIR_COSTING' => 'on']);
        $value = (int) DB::table('stock_balances')->where('outlet_id', $this->outlet->id)->where('qty_milli', '>', 0)->sum('value');
        expect($this->actingAs($this->owner)->get('/dashboard')->viewData('page')['props']['stock']['value'])->toBe($value)->toBeGreaterThan(0);
    });
});

/*
 * FT-RPT-04 (VS16-D): the Beranda props keep the shape of contracts/dashboard.example.json, the synthetic
 * example of docs/DASHBOARD-DATA-CONTRACTS.md. Keys and JSON types must match; null is allowed either way
 * (nullable figures); list items may omit keys that only some example items carry (optional keys).
 */
function dashboardShapeDiff(mixed $example, mixed $actual, string $path = '$', bool $extraAllowed = false): array
{
    $type = fn (mixed $v): string => match (true) {
        $v === null => 'null', is_bool($v) => 'bool', is_int($v) => 'int', is_string($v) => 'string',
        is_array($v) && array_is_list($v) && $v !== [] => 'list', is_array($v) => 'object', default => gettype($v),
    };
    // Link parameters are free-form per target list; nullable values match any type.
    if ($example === null || $actual === null || preg_match('/\.(params|query)$/', $path) === 1) {
        return [];
    }
    if (is_array($example) && array_is_list($example) && $example !== []) {
        if (! is_array($actual) || ! array_is_list($actual)) {
            return ["$path: expected a list, got {$type($actual)}"];
        }
        $items = array_filter($example, 'is_array');
        if ($items === []) {
            $diffs = [];
            foreach ($actual as $i => $value) {
                if ($type($value) !== $type($example[0]) && $value !== null) {
                    $diffs[] = "{$path}[$i]: expected {$type($example[0])}, got {$type($value)}";
                }
            }

            return $diffs;
        }
        $keys = array_unique(array_merge(...array_map('array_keys', $items)));
        $required = array_values(array_intersect(...array_map('array_keys', array_values($items))));
        $diffs = [];
        foreach ($actual as $i => $item) {
            if (! is_array($item)) {
                $diffs[] = "{$path}[$i]: expected an object";

                continue;
            }
            foreach (array_diff($required, array_keys($item)) as $missing) {
                $diffs[] = "{$path}[$i].$missing: missing";
            }
            foreach (array_diff(array_keys($item), $keys) as $extra) {
                $diffs[] = "{$path}[$i].$extra: not in the example";
            }
            foreach ($item as $key => $value) {
                $model = collect($items)->first(fn ($e) => array_key_exists($key, $e) && $e[$key] !== null);
                if ($model !== null) {
                    array_push($diffs, ...dashboardShapeDiff($model[$key], $value, "{$path}[$i].$key"));
                }
            }
        }

        return $diffs;
    }
    if (is_array($example)) {
        if (! is_array($actual) || ($actual !== [] && array_is_list($actual))) {
            return ["$path: expected an object, got {$type($actual)}"];
        }
        $diffs = [];
        foreach ($example as $key => $value) {
            if (! array_key_exists($key, $actual)) {
                $diffs[] = "$path.$key: missing";
            } else {
                array_push($diffs, ...dashboardShapeDiff($value, $actual[$key], "$path.$key"));
            }
        }
        if (! $extraAllowed) {
            foreach (array_diff(array_keys($actual), array_keys($example)) as $extra) {
                $diffs[] = "$path.$extra: not in the example";
            }
        }

        return $diffs;
    }

    return $type($example) === $type($actual) ? [] : ["$path: expected {$type($example)}, got {$type($actual)}"];
}

/*
 * HOME-ATTN-BACKUP (KASIR-GAP-001, docs/09 §6.4): the Backup & Pemulihan warnings reach the Owner's Beranda
 * as one attention item that lists them and opens Backup & Pemulihan; nobody without backup.manage sees it.
 */
describe('FT-RPT-02 backup attention (HOME-ATTN-BACKUP)', function () {
    function backupItem(User $user): ?array
    {
        $attention = test()->actingAs($user)->get('/dashboard')->assertOk()->viewData('page')['props']['attention'] ?? [];

        return collect($attention)->firstWhere('id', 'HOME-ATTN-BACKUP');
    }

    function backupRunAt(string $status, string $finishedUtc): void
    {
        DB::table('backup_runs')->insert([
            'uuid' => (string) Str::uuid(), 'kind' => 'daily', 'status' => $status, 'queued_at' => $finishedUtc, 'started_at' => $finishedUtc,
            'finished_at' => $finishedUtc, 'file_name' => $status === 'VERIFIED' ? 'kasir-latansa_aaaaaaaa_'.Str::random(8).'_daily.klb' : null,
            'size' => $status === 'VERIFIED' ? 1000 : null, 'sha256' => $status === 'VERIFIED' ? str_repeat('b', 64) : null,
            'key_id' => 'abcdef0123456789', 'failure_reason' => $status === 'FAILED' ? 'DISK_LOW' : null,
        ]);
    }

    it('lists every backup warning of a fresh install for the Owner and opens Backup & Pemulihan', function () {
        atWib('2026-12-05 15:00');

        expect(backupItem($this->owner))->toBe([
            'id' => 'HOME-ATTN-BACKUP', 'count' => 4, 'warnings' => ['NO_KEY', 'BACKUP_OVERDUE', 'EXTERNAL_OVERDUE', 'WORKER_STALE'],
            'route' => 'admin.backup.index', 'params' => [],
        ])->and(backupItem($this->admin))->toBeNull(); // Kasir has no Beranda; Admin Operasional lacks backup.manage
    });

    it('shows a failed backup on the next load and drops it once a later backup is verified', function () {
        atWib('2026-12-05 15:00'); // 08:00 UTC
        $params = BackupKey::newParameters();
        $public = BackupKey::publicKey(BackupKey::keyPair(BackupKey::generateCode(), $params));
        DB::table('backup_keys')->insert(['key_id' => BackupKey::keyId($public), 'public_key' => DB::raw("decode('".bin2hex($public)."', 'hex')"),
            'salt' => DB::raw("decode('".bin2hex($params['salt'])."', 'hex')"), 'opslimit' => $params['opslimit'], 'memlimit' => $params['memlimit'],
            'active' => true, 'created_by' => $this->owner->id, 'created_at' => '2026-12-01 00:00:00']);
        backupRunAt('VERIFIED', '2026-12-05 02:30:00');
        $run = DB::table('backup_runs')->value('id');
        DB::table('backup_transfers')->insert(['backup_run_id' => $run, 'user_id' => $this->owner->id, 'method' => 'FSA', 'stage' => 'FILE_VERIFIED', 'created_at' => '2026-12-03 10:00:00']);
        DB::table('ops_status')->insert(['id' => 1, 'last_heartbeat_at' => '2026-12-05 07:59:00', 'worker_version' => 'abc123', 'backups_free_bytes' => 600, 'backups_total_bytes' => 1000]);
        expect(backupItem($this->owner))->toBeNull();

        backupRunAt('FAILED', '2026-12-05 05:00:00');
        expect(backupItem($this->owner))->toMatchArray(['count' => 1, 'warnings' => ['BACKUP_FAILED']]);

        backupRunAt('VERIFIED', '2026-12-05 07:00:00');
        expect(backupItem($this->owner))->toBeNull();
    });
});

describe('FT-RPT-04 Beranda data contract (VS16-D)', function () {
    it('keeps the shape of contracts/dashboard.example.json for the Owner and Admin Operasional', function () {
        reportDataset();
        config(['kasir.flags.KASIR_COSTING' => 'on']); // every figure of the example is present
        $example = json_decode((string) file_get_contents(base_path('contracts/dashboard.example.json')), true, flags: JSON_THROW_ON_ERROR);

        $owner = $this->actingAs($this->owner)->get('/dashboard?period=this_month')->assertOk()->viewData('page')['props'];
        $admin = $this->actingAs($this->admin)->get('/dashboard')->assertOk()->viewData('page')['props'];

        // Shared Inertia props (auth, flash, …) sit beside the page props at the top level only.
        expect(dashboardShapeDiff($example['executive'], $owner, extraAllowed: true))->toBe([])
            ->and(dashboardShapeDiff($example['operational'], $admin, extraAllowed: true))->toBe([])
            ->and($owner['composition'])->toBe('executive')->and($admin['composition'])->toBe('operational')
            // The dataset fills the lists the comparison walks through.
            ->and($owner['top'])->not->toBeEmpty()->and($owner['recent'])->not->toBeEmpty()->and($owner['openShifts'])->not->toBeEmpty();
    });

    it('reports a changed key or type as a difference', function () {
        $example = ['a' => 1, 'b' => ['x' => 'y'], 'c' => [['n' => 1, 'o' => 'p'], ['n' => 2]]];
        expect(dashboardShapeDiff($example, ['a' => 1, 'b' => ['x' => 'z'], 'c' => [['n' => 3]]]))->toBe([])
            ->and(dashboardShapeDiff($example, ['a' => 1.5, 'b' => ['x' => 'y'], 'c' => []]))->toBe(['$.a: expected int, got double'])
            ->and(dashboardShapeDiff($example, ['a' => 1, 'b' => [], 'c' => [['o' => 'p']], 'd' => 0]))->toBe(['$.b.x: missing', '$.c[0].n: missing', '$.d: not in the example']);
    });
});

describe('KASIR-F17-103 blind shift totals in reports', function () {
    it('hides total and expectedCash of an OPEN shift from every viewer until counted', function () {
        reportDataset();

        // Admin has an OPEN shift in reportDataset(): its row stays blind, while Rina's closed shift is visible.
        $adminShifts = $this->actingAs($this->admin)->get('/reports?tab=shifts')->assertOk()->viewData('page')['props']['report']['shifts'];
        $ownOpen = collect($adminShifts)->firstWhere('status', 'OPEN');
        expect($ownOpen)->not->toBeNull()
            ->and($ownOpen['sales'])->toBe(5)
            ->and($ownOpen['total'])->toBeNull()
            ->and($ownOpen['expectedCash'])->toBeNull();

        // The Owner, who may count it too, gets neither figure; the total of the list covers the shown amounts only.
        $ownerReport = $this->actingAs($this->owner)->get('/reports?tab=shifts')->assertOk()->viewData('page')['props']['report'];
        $seenByOwner = collect($ownerReport['shifts'])->firstWhere('id', $ownOpen['id']);
        expect($seenByOwner['total'])->toBeNull()
            ->and($seenByOwner['expectedCash'])->toBeNull()
            ->and($ownerReport['total'])->toBe(0)->and($ownerReport['uncounted'])->toBe(1);

        // The CSV says the same for both.
        foreach ([$this->admin, $this->owner] as $viewer) {
            $rows = collect(csvRows($this->actingAs($viewer)->get('/reports/export?tab=shifts')->streamedContent()));
            $openCsv = $rows->first(fn (array $r) => ($r[2] ?? null) === 'OPEN');
            expect($openCsv)->not->toBeNull()
                ->and($openCsv[5])->toBe('5')
                ->and($openCsv[6])->toBe('')
                ->and($openCsv[7])->toBe('')
                ->and($rows->first(fn (array $r) => ($r[0] ?? null) === 'Total')[6])->toBe('0')
                ->and($rows->last())->toBe(['Belum termasuk 1 shift yang belum dihitung']);
        }

        // Once counted, Admin sees their own shift's total and expectedCash.
        $this->actingAs($this->admin)->postJson("/shifts/{$ownOpen['id']}/count", [
            'client_uuid' => (string) Str::uuid(),
            'counted_cash' => 35_000,
        ])->assertOk();
        $countedShifts = $this->actingAs($this->admin)->get('/reports?tab=shifts')->assertOk()->viewData('page')['props']['report']['shifts'];
        $ownCounted = collect($countedShifts)->firstWhere('id', $ownOpen['id']);
        expect($ownCounted['total'])->toBe(58_000)
            ->and($ownCounted['expectedCash'])->toBe(35_000);
    });
});
