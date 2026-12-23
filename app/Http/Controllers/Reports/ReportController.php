<?php

namespace App\Http\Controllers\Reports;

use App\Support\OutletContext;
use App\Support\Permissions;
use App\Support\Reports\DateRange;
use App\Support\Reports\Metrics;
use App\Support\Reports\ReportCsv;
use App\Support\Shifts\ShiftCash;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * reports.index (SCR-REPORTS, BR-30): one tab at a time for a WIB period of at most 366 days in the
 * active outlet. Laba kotor and stock values need reports.costing with KASIR_COSTING=on (R7, R8).
 */
class ReportController
{
    public const TABS = ['summary', 'products', 'payments', 'shifts', 'cash', 'returns', 'stock', 'profit'];

    private const ROWS = 500;

    /**
     * KASIR-DEF-008: the screen lists at most ROWS rows per list (the stock list twice as many) and reports, per
     * cut list, how many rows there are in all (`more`); the export (RPT-EXPORT) lists every row.
     */
    private bool $export = false;

    /** @var array<string, int> */
    private array $more = [];

    /** The tab names of the screen (REPORT_TAB_LABEL in resources/js/lib/reports.ts). */
    private const TAB_LABEL = ['summary' => 'Ringkasan', 'products' => 'Produk', 'payments' => 'Pembayaran', 'shifts' => 'Kasir & shift', 'cash' => 'Kas masuk/keluar', 'returns' => 'Retur & batal', 'stock' => 'Stok', 'profit' => 'Laba kotor'];

    public function index(Request $request, OutletContext $outlet): Response
    {
        [$tab, $from, $to, $costing, $metrics] = $this->resolve($request, $outlet);

        return Inertia::render('reports/index', [
            'tab' => $tab,
            'period' => ['from' => $from, 'to' => $to],
            'tabs' => array_values(array_filter(self::TABS, fn ($t) => $t !== 'profit' || $costing)),
            'summary' => $metrics->summary(),
            'report' => $this->body($tab, $metrics, $outlet->id(), $from, $to, $costing),
            'can' => [
                'sales' => Permissions::has($request->user(), 'sales.view_all'), 'shifts' => Permissions::has($request->user(), 'shift.manage'),
                'stock' => Permissions::has($request->user(), 'stock.view'), 'costing' => $costing,
            ],
        ]);
    }

    /** reports.export (RPT-EXPORT): the tab, period and outlet of the screen as a CSV download (CAP-52). */
    public function export(Request $request, OutletContext $outlet): StreamedResponse
    {
        [$tab, $from, $to, $costing, $metrics] = $this->resolve($request, $outlet);
        $this->export = true;
        $rows = ReportCsv::rows($tab, self::TAB_LABEL[$tab], $outlet->current()->name, $from, $to, $metrics->summary(),
            $this->body($tab, $metrics, $outlet->id(), $from, $to, $costing));

        return response()->streamDownload(function () use ($rows) {
            echo "\xEF\xBB\xBF";
            foreach ($rows as $row) {
                echo ReportCsv::line($row);
            }
        }, "laporan-{$tab}-{$from}_{$to}.csv", [
            'Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The validated tab and WIB period shared by the screen and the export (same rules, BR-30).
     *
     * @return array{0: string, 1: string, 2: string, 3: bool, 4: Metrics}
     */
    private function resolve(Request $request, OutletContext $outlet): array
    {
        abort_if($outlet->id() === null, 404);
        $costing = Permissions::flagOn('KASIR_COSTING') && Permissions::has($request->user(), 'reports.costing');
        $data = $request->validate([
            'tab' => ['nullable', Rule::in(self::TABS)],
            'period' => ['nullable', Rule::in([...DateRange::PRESETS, 'custom'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ], ['to.after_or_equal' => 'Tanggal akhir sebelum tanggal awal.', 'from.*' => 'Tanggal tidak valid.', 'to.date_format' => 'Tanggal tidak valid.', 'period.in' => 'Periode tidak dikenal.']);
        $tab = $data['tab'] ?? 'summary';
        abort_if($tab === 'profit' && ! $costing, 403);

        $now = CarbonImmutable::now('Asia/Jakarta');
        $today = $now->toDateString();
        $from = $data['from'] ?? $today;
        $to = $data['to'] ?? ($data['from'] ?? $today);
        // VS16-B: a preset from Beranda's range (period=this_month, …) names the same WIB dates; explicit dates win.
        if (! isset($data['from']) && ! isset($data['to']) && ($data['period'] ?? 'custom') !== 'custom') {
            $preset = DateRange::preset($data['period'], $now);
            [$from, $to] = [$preset->from, $preset->to];
        }
        if ($from > $to) {
            throw ValidationException::withMessages(['to' => 'Tanggal akhir sebelum tanggal awal.']);
        }
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 365) {
            throw ValidationException::withMessages(['to' => 'Rentang tanggal paling lama 366 hari.']);
        }

        return [$tab, $from, $to, $costing, new Metrics([$outlet->id()], $from, $to)];
    }

    private function body(string $tab, Metrics $metrics, int $outletId, string $from, string $to, bool $costing): array
    {
        $outlets = [$outletId];
        $this->more = [];

        $body = match ($tab) {
            'summary' => ['days' => collect($metrics->trend(false))->map(fn ($net, $date) => ['date' => $date, 'net' => $net])->values()->all()],
            'products' => ['products' => $this->slice($metrics->products(), 'products'), 'categories' => $metrics->categories()],
            'payments' => $this->payments($metrics),
            'shifts' => $this->shifts($outlets, $from, $to),
            'cash' => $this->cash($outlets, $from, $to),
            'returns' => $this->returnsAndVoids($outlets, $from, $to),
            'stock' => $this->stock($outletId, $costing),
            'profit' => $this->profit($metrics),
        };

        return $body + ['more' => (object) $this->more];
    }

    /** A list of the screen, cut to `$limit` rows with its full count kept in `more`; the export takes every row. */
    private function capped(Builder $query, string $key, int $limit = self::ROWS): Builder
    {
        if ($this->export) {
            return $query;
        }
        $total = (clone $query)->reorder()->count();
        if ($total > $limit) {
            $this->more[$key] = $total;
        }

        return $query->limit($limit);
    }

    /** The same as capped() for a list that is already in memory. */
    private function slice(array $rows, string $key): array
    {
        if ($this->export || count($rows) <= self::ROWS) {
            return $rows;
        }
        $this->more[$key] = count($rows);

        return array_slice($rows, 0, self::ROWS);
    }

    /** Pembayaran: the methods of the counted shifts with their total, and how many shifts are left out (BR-09, BR-30). */
    private function payments(Metrics $metrics): array
    {
        $methods = $metrics->payments();

        return ['methods' => $methods, 'total' => array_sum(array_column($methods, 'amount')), 'uncounted' => $metrics->uncountedShifts()];
    }

    /**
     * Kasir dan shift (BR-09): shifts still open or counted, then the period's shifts; closed ones show their frozen
     * figures. A shift that is still OPEN shows no amount to anyone and stays out of the total, on screen and in the CSV.
     */
    private function shifts(array $outlets, string $from, string $to): array
    {
        $base = fn () => DB::table('shifts as h')->whereIn('h.outlet_id', $outlets)
            ->where(fn ($w) => $w->whereBetween('h.business_date', [$from, $to])->orWhereIn('h.status', ['OPEN', 'COUNTED']));
        // KASIR-DEF-008: the totals cover every shift of the list, also those past the cut.
        $sold = DB::table('sales as s')->joinSub($base()->select(['h.id', 'h.status']), 'h', 'h.id', '=', 's.shift_id')->where('s.status', 'COMPLETED')
            ->selectRaw("count(*) AS n, coalesce(sum(s.grand_total) FILTER (WHERE h.status <> 'OPEN'), 0) AS total")->first();

        return [
            'shifts' => $this->shiftRows($base),
            'count' => $base()->count(),
            'sales' => (int) $sold->n,
            'total' => (int) $sold->total,
            'uncounted' => $base()->where('h.status', 'OPEN')->count(),
        ];
    }

    /** @param  \Closure(): Builder  $base */
    private function shiftRows(\Closure $base): array
    {
        return $this->capped($base()->join('users as u', 'u.id', '=', 'h.user_id')
            ->orderByRaw("h.status = 'CLOSED'")->orderByDesc('h.opened_at'), 'shifts')
            ->get(['h.id', 'h.status', 'h.opened_at', 'h.closed_at', 'h.opening_float', 'h.cash_sales', 'h.cash_refunds', 'h.cash_in', 'h.cash_out', 'h.expected_cash', 'h.counted_cash', 'h.difference', 'u.name as cashier',
                DB::raw('(SELECT c1.counted_cash - c1.expected_cash FROM shift_counts c1 WHERE c1.shift_id = h.id AND c1.seq = 1) AS first_difference'),
                DB::raw('(SELECT count(*) > 1 FROM shift_counts c WHERE c.shift_id = h.id) AS recounted'),
                DB::raw("(SELECT count(*) FROM sales s WHERE s.shift_id = h.id AND s.status = 'COMPLETED') AS sales"),
                DB::raw("(SELECT coalesce(sum(s.grand_total), 0) FROM sales s WHERE s.shift_id = h.id AND s.status = 'COMPLETED') AS total")])
            ->map(function ($h) {
                $closed = $h->status === 'CLOSED';
                // BR-09: a shift stays blind for every viewer until its cash is counted.
                $blind = $h->status === 'OPEN';

                return [
                    'id' => (int) $h->id, 'status' => $h->status, 'cashier' => $h->cashier, 'openedAt' => $h->opened_at, 'closedAt' => $h->closed_at,
                    // KASIR-F17-103: the sales total is hidden alongside the expected cash (BR-09).
                    'sales' => (int) $h->sales, 'total' => $blind ? null : (int) $h->total,
                    'expectedCash' => $blind ? null : ($closed ? (int) $h->expected_cash : ShiftCash::totals((int) $h->id)['expected_cash']),
                    'countedCash' => $h->counted_cash === null ? null : (int) $h->counted_cash,
                    'difference' => $closed ? (int) $h->difference : null,
                    // KASIR-GAP-009: the first count's difference of a recounted shift that did not match at first.
                    'firstDifference' => $closed && $h->recounted && (int) $h->first_difference !== 0 ? (int) $h->first_difference : null,
                ];
            })->all();
    }

    /**
     * Kas masuk/keluar (KASIR-GAP-005): the cash movements of the counted shifts of the period, by the shift's
     * business date. Σ per reason and direction per day, Σ per reason over the period (equal to the Σ
     * cash in and cash out of those shifts, BR-09) and the latest movements with their notes. The movements of a
     * shift still OPEN are left out until its cash is counted; `uncounted` says how many shifts that is.
     */
    private function cash(array $outlets, string $from, string $to): array
    {
        $all = fn () => DB::table('cash_movements as m')->join('shifts as h', 'h.id', '=', 'm.shift_id')
            ->whereIn('m.outlet_id', $outlets)->whereBetween('h.business_date', [$from, $to]);
        $base = fn () => $all()->where('h.status', '<>', 'OPEN');
        $order = fn (string $direction, string $reason): string => ($direction === 'in' ? '0' : '1').array_search($reason, ShiftCash::REASONS, true);

        $days = $base()->groupBy('h.business_date', 'm.direction', 'm.reason')
            ->selectRaw('h.business_date AS date, m.direction, m.reason, count(*) AS n, sum(m.amount) AS amount')->get()
            ->map(fn ($r) => ['date' => (string) $r->date, 'direction' => $r->direction, 'reason' => $r->reason, 'count' => (int) $r->n, 'amount' => (int) $r->amount])
            ->sortBy(fn ($r) => $r['date'].$order($r['direction'], $r['reason']))->values();
        $reasons = $days->groupBy(fn ($r) => $r['direction'].':'.$r['reason'])
            ->map(fn ($g) => ['direction' => $g[0]['direction'], 'reason' => $g[0]['reason'], 'count' => $g->sum('count'), 'amount' => $g->sum('amount')])
            ->sortBy(fn ($r) => $order($r['direction'], $r['reason']))->values();

        return [
            'days' => $days->all(),
            'reasons' => $reasons->all(),
            'totalIn' => (int) $reasons->where('direction', 'in')->sum('amount'),
            'totalOut' => (int) $reasons->where('direction', 'out')->sum('amount'),
            'count' => (int) $reasons->sum('count'),
            'uncounted' => $all()->where('h.status', 'OPEN')->distinct()->count('m.shift_id'),
            'movements' => $this->capped($base()->join('users as u', 'u.id', '=', 'm.user_id')->orderByDesc('m.id'), 'movements')
                ->get(['m.id', 'm.shift_id', 'h.business_date', 'm.direction', 'm.amount', 'm.reason', 'm.note', 'm.created_at', 'u.name as user'])
                ->map(fn ($m) => ['id' => (int) $m->id, 'shift' => (int) $m->shift_id, 'date' => (string) $m->business_date, 'direction' => $m->direction, 'amount' => (int) $m->amount,
                    'reason' => $m->reason, 'note' => $m->note, 'at' => $m->created_at, 'user' => $m->user])->all(),
        ];
    }

    /** Retur dan batal: returns by return date and the voided sales of the period. */
    private function returnsAndVoids(array $outlets, string $from, string $to): array
    {
        $returns = fn () => DB::table('sale_returns as r')->whereIn('r.outlet_id', $outlets)->whereBetween('r.business_date', [$from, $to]);
        $voids = fn () => DB::table('sales as s')->whereIn('s.outlet_id', $outlets)->where('s.status', 'VOIDED')->whereBetween('s.business_date', [$from, $to]);

        return [
            // KASIR-DEF-008: counts and totals over every row, also those past the cut.
            'returnCount' => $returns()->count(),
            'returnTotal' => (int) $returns()->sum('r.refund_amount'),
            'voidCount' => $voids()->count(),
            'voidTotal' => (int) $voids()->sum('s.grand_total'),
            'returns' => $this->capped($returns()->join('sales as s', 's.id', '=', 'r.sale_id')->join('users as u', 'u.id', '=', 'r.user_id')->orderByDesc('r.id'), 'returns')
                ->get(['r.number', 's.number as sale', 'r.refund_amount', 'r.refund_method_name', 'r.reason', 'r.created_at', 'u.name as user'])
                ->map(fn ($r) => ['number' => $r->number, 'sale' => $r->sale, 'amount' => (int) $r->refund_amount, 'method' => $r->refund_method_name, 'reason' => $r->reason, 'at' => $r->created_at, 'user' => $r->user])->all(),
            'voids' => $this->capped($voids()->join('users as u', 'u.id', '=', 's.voided_by')->orderByDesc('s.voided_at')->orderByDesc('s.id'), 'voids')
                ->get(['s.number', 's.grand_total', 's.void_reason', 's.voided_at', 'u.name as user'])
                ->map(fn ($s) => ['number' => $s->number, 'total' => (int) $s->grand_total, 'reason' => $s->void_reason, 'at' => $s->voided_at, 'user' => $s->user])->all(),
        ];
    }

    /**
     * Stok: active tracked products with balances; low per BR-30; values only with costing. The figures are SQL
     * aggregates over every product, never counts of the listed rows (KASIR-DEF-008); the export streams every row.
     */
    private function stock(int $outletId, bool $costing): array
    {
        $tracked = fn () => DB::table('products as p')
            ->leftJoin('stock_balances as b', fn ($j) => $j->on('b.product_id', '=', 'p.id')->where('b.outlet_id', $outletId))
            ->where('p.track_stock', true)->where('p.is_active', true);
        $list = $this->capped($tracked()->join('units as u', 'u.id', '=', 'p.unit_id')
            ->orderByRaw('p.min_stock_milli > 0 AND coalesce(b.qty_milli, 0) <= p.min_stock_milli DESC')->orderByRaw('lower(p.name)')->orderBy('p.id')
            ->select(['p.id', 'p.code', 'p.name', 'u.code as unit', 'p.min_stock_milli', DB::raw('coalesce(b.qty_milli, 0) AS qty'), DB::raw('coalesce(b.value, 0) AS value')]), 'items', self::ROWS * 2);
        $item = fn ($r) => [
            'productId' => (int) $r->id, 'code' => $r->code, 'name' => $r->name, 'unit' => $r->unit, 'qtyMilli' => (int) $r->qty, 'minMilli' => (int) $r->min_stock_milli,
            'low' => (int) $r->min_stock_milli > 0 && (int) $r->qty <= (int) $r->min_stock_milli, 'value' => $costing ? (int) $r->value : null,
        ];

        return [
            // The export reads the list in chunks while it writes the file.
            'items' => $this->export ? $list->lazy(500)->map($item) : $list->get()->map($item)->all(),
            'tracked' => $tracked()->count(),
            'low' => $tracked()->where('p.min_stock_milli', '>', 0)->whereRaw('coalesce(b.qty_milli, 0) <= p.min_stock_milli')->count(),
            'totalValue' => $costing ? (int) DB::table('stock_balances as b')->join('products as p', 'p.id', '=', 'b.product_id')
                ->where('b.outlet_id', $outletId)->where('p.track_stock', true)->where('p.is_active', true)->sum('b.value') : null,
            // KASIR-GAP-014: a balance of an inactive or untracked product is listed apart, so the stock value and
            // these values add up to every balance of the outlet.
            'excluded' => $this->capped(DB::table('stock_balances as b')->join('products as p', 'p.id', '=', 'b.product_id')->join('units as u', 'u.id', '=', 'p.unit_id')
                ->where('b.outlet_id', $outletId)->where(fn ($q) => $q->where('p.track_stock', false)->orWhere('p.is_active', false))
                ->where(fn ($q) => $q->where('b.qty_milli', '!=', 0)->orWhere('b.value', '!=', 0))
                ->orderByRaw('lower(p.name)'), 'excluded')
                ->get(['p.id', 'p.code', 'p.name', 'u.code as unit', 'p.is_active', 'p.track_stock', 'b.qty_milli', 'b.value'])
                ->map(fn ($r) => ['productId' => (int) $r->id, 'code' => $r->code, 'name' => $r->name, 'unit' => $r->unit, 'qtyMilli' => (int) $r->qty_milli,
                    'reason' => $r->is_active ? 'untracked' : 'inactive', 'value' => $costing ? (int) $r->value : null])->all(),
            'excludedValue' => $costing ? (int) DB::table('stock_balances as b')->join('products as p', 'p.id', '=', 'b.product_id')
                ->where('b.outlet_id', $outletId)->where(fn ($q) => $q->where('p.track_stock', false)->orWhere('p.is_active', false))->sum('b.value') : null,
        ];
    }

    private function profit(Metrics $metrics): array
    {
        $costs = $metrics->productCosts();

        return [
            'costing' => $metrics->costing(),
            'products' => $this->slice(collect($metrics->products())->map(fn ($p) => $p + [
                'cost' => $costs[$p['productId']]['cost'] ?? 0,
                'profit' => $p['amount'] - ($costs[$p['productId']]['cost'] ?? 0),
                'costMissing' => ($costs[$p['productId']]['missing'] ?? 0) > 0,
            ])->values()->all(), 'products'),
        ];
    }
}
