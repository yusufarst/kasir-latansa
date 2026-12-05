<?php

use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Unit;
use App\Models\User;
use App\Support\Catalog\ReferenceData;
use App\Support\Stock\Receiving;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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

function reportShift(User $user, int $float = 100_000): Shift
{
    test()->actingAs($user)->post('/shifts', ['opening_float' => $float, 'client_uuid' => (string) Str::uuid()]);

    return Shift::query()->where('user_id', $user->id)->whereIn('status', ['OPEN', 'COUNTED'])->sole();
}

/**
 * The fixed dataset: yesterday 10:00 one sale of 18.000 and 20:00 one of 5.000; today (15:00 WIB)
 * three sales (10.000 cash, 18.000 QRIS, 7.000 cash), one void (5.000) and a return of one pulpen
 * (5.000 cash, restocked); Rina's shift closed today 10.000 short.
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
            ->where('tabs', ['summary', 'products', 'payments', 'shifts', 'returns', 'stock', 'profit']));

        $this->actingAs($this->owner)->get('/reports?tab=payments')->assertInertia(fn (Assert $p) => $p
            ->where('report.methods', [['method' => 'Tunai', 'kind' => 'cash', 'amount' => 12_000], ['method' => 'QRIS', 'kind' => 'noncash', 'amount' => 18_000]]));
        $this->actingAs($this->owner)->get('/reports?tab=products')->assertInertia(fn (Assert $p) => $p
            ->where('report.products.0.name', 'Buku tulis')->where('report.products.0.amount', 18_000)
            ->where('report.products.1.name', 'Pulpen')->where('report.products.1.qtyMilli', 2_000)->where('report.products.1.amount', 10_000)
            ->where('report.products.2.qtyMilli', 4_000)
            ->where('report.categories', [['category' => 'Buku', 'amount' => 18_000], ['category' => 'ATK', 'amount' => 10_000], ['category' => 'Tanpa kategori', 'amount' => 2_000]]));
        $this->actingAs($this->owner)->get('/reports?tab=profit')->assertInertia(fn (Assert $p) => $p
            ->where('report.costing', ['cost' => 10_000, 'profit' => 20_000, 'missingLines' => 0, 'missingProducts' => 0]));
        $this->actingAs($this->owner)->get('/reports?tab=returns')->assertInertia(fn (Assert $p) => $p
            ->has('report.returns', 1)->where('report.returns.0.amount', 5_000)->has('report.voids', 1)->where('report.voids.0.total', 5_000));
        $this->actingAs($this->owner)->get('/reports?tab=shifts')->assertInertia(fn (Assert $p) => $p
            ->has('report.shifts', 2)->where('report.shifts.0.status', 'OPEN')->where('report.shifts.0.sales', 5)
            ->where('report.shifts.1.status', 'CLOSED')->where('report.shifts.1.difference', -10_000));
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
            ->where('report.totalValue', null)->where('report.items.0.value', null)->where('tabs', ['summary', 'products', 'payments', 'shifts', 'returns', 'stock']));
        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('costing.profit', 20_000));

        config(['kasir.flags.KASIR_COSTING' => 'off']);
        $this->actingAs($this->owner)->get('/reports?tab=profit')->assertForbidden();
        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('costing', null));
        $this->actingAs($this->kasir)->get('/reports')->assertForbidden();
        $this->actingAs($this->kasir)->get('/dashboard')->assertForbidden();
    });
    it('keeps the expected cash of the viewer\'s own open shift blind (BR-09)', function () {
        reportDataset();
        $expected = 18_000 + 5_000 + 10_000 + 7_000 - 5_000;
        $open = fn (array $rows) => collect($rows)->firstWhere('status', 'OPEN');

        expect($open($this->actingAs($this->owner)->get('/reports?tab=shifts')->viewData('page')['props']['report']['shifts'])['expectedCash'])->toBe($expected)
            ->and($open($this->actingAs($this->admin)->get('/reports?tab=shifts')->viewData('page')['props']['report']['shifts'])['expectedCash'])->toBeNull()
            ->and($this->actingAs($this->owner)->get('/dashboard')->viewData('page')['props']['openShifts'][0]['expectedCash'])->toBe($expected)
            ->and($this->actingAs($this->admin)->get('/dashboard')->viewData('page')['props']['openShifts'][0]['expectedCash'])->toBeNull();
    });
});

describe('FT-RPT-02', function () {
    it('equals the reports for today, 7 days and 30 days, with breakdowns adding up to net sales', function () {
        reportDataset();
        foreach (['today' => '2026-12-05', '7d' => '2026-11-29', '30d' => '2026-11-06'] as $period => $from) {
            $report = $this->actingAs($this->owner)->get("/reports?from=$from&to=2026-12-05")->viewData('page')['props']['summary'];
            $this->actingAs($this->owner)->get("/dashboard?period=$period")->assertOk()->assertInertia(fn (Assert $p) => $p
                ->component('dashboard')->where('composition', 'executive')->where('period.from', $from)
                ->where('kpis.net.value', $report['net'])->where('kpis.transactions.value', $report['transactions'])->where('kpis.average.value', $report['average'])
                ->where('mix.payments', fn ($rows) => collect($rows)->sum('amount') === $report['net'])
                ->where('mix.categories', fn ($rows) => collect($rows)->sum('amount') === $report['net']));
        }
    });

    it('compares today with yesterday up to the same time and lists attention items that match their lists', function () {
        reportDataset();
        $page = $this->actingAs($this->owner)->get('/dashboard')->assertOk()->viewData('page')['props'];
        // Yesterday up to 15:00 holds only the 10:00 sale of 18.000; the 20:00 one stays out.
        expect($page['kpis']['net'])->toBe(['value' => 30_000, 'baseline' => 18_000])
            ->and($page['kpis']['transactions'])->toBe(['value' => 3, 'baseline' => 1])
            ->and($page['kpis']['cash'])->toBe(['value' => -10_000, 'baseline' => null, 'closed' => 1])
            ->and($page['trend']['unit'])->toBe('hour')->and($page['trend']['points'][9]['value'])->toBe(30_000)
            ->and($page['trend']['points'][20]['baseline'])->toBe(5_000)->and($page['trend']['points'][15]['final'])->toBeFalse()
            ->and($page['top'][0]['name'])->toBe('Buku tulis')->and($page['recent'])->toHaveCount(5)
            ->and($page['openShifts'])->toHaveCount(1)->and($page['openShifts'][0]['expectedCash'])->toBe(18_000 + 5_000 + 10_000 + 7_000 - 5_000);

        $items = collect($page['attention'])->keyBy('id');
        expect($items->keys()->all())->toBe(['HOME-ATTN-CASH', 'HOME-ATTN-VOIDS', 'HOME-ATTN-LOW'])
            ->and($items['HOME-ATTN-CASH']['route'])->toBe('shifts.show')
            ->and($items['HOME-ATTN-VOIDS']['count'])->toBe(1);
        $low = $this->actingAs($this->owner)->getJson('/stock?filter=low')->json('total');
        expect($items['HOME-ATTN-LOW']['count'])->toBe($low);
    });

    it('shows the empty state data for a period without sales and keeps the query count flat', function () {
        atWib('2026-12-05 15:00');
        $this->actingAs($this->owner)->get('/dashboard')->assertInertia(fn (Assert $p) => $p
            ->where('summary.transactions', 0)->where('kpis.net', ['value' => 0, 'baseline' => null])->where('top', [])
            ->where('attention', fn ($items) => collect($items)->pluck('id')->all() === ['HOME-ATTN-LOW'])); // Buku tulis: 0 of minimum 5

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
