<?php

namespace App\Support\Reports;

use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The report metrics of BR-30 and docs/03 §9, defined once and read by Beranda and Laporan alike so
 * their figures always agree. Periods filter `business_date` (WIB dates, inclusive); `$until`, when
 * given, also cuts sales and returns at a moment (Beranda's "kemarin up to the same time"). Voided
 * sales never enter a sales metric. Every method runs a fixed number of aggregate queries, whatever
 * the number of sales.
 */
final class Metrics
{
    /**
     * @param  list<int>  $outlets
     */
    public function __construct(private array $outlets, private string $from, private string $to, private ?string $until = null) {}

    /** @return array{gross: int, discount: int, returns: int, net: int, transactions: int, average: int, voided: int, voidedTotal: int} */
    public function summary(): array
    {
        $sales = $this->sales()->selectRaw("
            coalesce(sum(s.subtotal) FILTER (WHERE s.status = 'COMPLETED'), 0) AS gross,
            coalesce(sum(s.discount_amount) FILTER (WHERE s.status = 'COMPLETED'), 0) AS discount,
            coalesce(sum(s.grand_total) FILTER (WHERE s.status = 'COMPLETED'), 0) AS grand,
            count(*) FILTER (WHERE s.status = 'COMPLETED') AS transactions,
            count(*) FILTER (WHERE s.status = 'VOIDED') AS voided,
            coalesce(sum(s.grand_total) FILTER (WHERE s.status = 'VOIDED'), 0) AS voided_total")->first();
        $returns = (int) $this->returns()->sum('r.refund_amount');
        $count = (int) $sales->transactions;

        return [
            'gross' => (int) $sales->gross,
            'discount' => (int) $sales->discount,
            'returns' => $returns,
            'net' => (int) $sales->gross - (int) $sales->discount - $returns,
            'transactions' => $count,
            'average' => $count > 0 ? Money::mulDiv((int) $sales->grand, 1, $count) : 0,
            'voided' => (int) $sales->voided,
            'voidedTotal' => (int) $sales->voided_total,
        ];
    }

    /**
     * Per metode: payments of completed sales minus refunds by refund method, of the shifts whose cash has been
     * counted (BR-09): the cash of a shift still OPEN would give its expected cash away. A sale belongs to the
     * shift that sold it, a refund to the shift that paid it. Adds up to net sales minus the net sales of the
     * uncountedShifts(), so exactly to net sales once every shift is counted.
     *
     * @return list<array{method: string, kind: string, amount: int}>
     */
    public function payments(): array
    {
        $paid = self::byCount($this->sales()->where('s.status', 'COMPLETED'), 's.shift_id', '<>')->join('sale_payments as p', 'p.sale_id', '=', 's.id')
            ->groupBy('p.payment_method_id')->selectRaw('p.payment_method_id AS id, sum(p.amount) AS amount')->pluck('amount', 'id');
        $refunded = self::byCount($this->returns(), 'r.shift_id', '<>')->groupBy('r.refund_method_id')->selectRaw('r.refund_method_id AS id, sum(r.refund_amount) AS amount')->pluck('amount', 'id');
        $ids = $paid->keys()->merge($refunded->keys())->unique()->all();

        return DB::table('payment_methods')->whereIn('id', $ids)->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'kind'])
            ->map(fn ($m) => ['method' => $m->name, 'kind' => $m->kind, 'amount' => (int) ($paid[$m->id] ?? 0) - (int) ($refunded[$m->id] ?? 0)])
            ->values()->all();
    }

    /** How many shifts payments() leaves out: still OPEN, with a sale or a refund in the period. */
    public function uncountedShifts(): int
    {
        return self::byCount($this->sales()->where('s.status', 'COMPLETED'), 's.shift_id', '=')->distinct()->pluck('s.shift_id')
            ->merge(self::byCount($this->returns(), 'r.shift_id', '=')->distinct()->pluck('r.shift_id'))->unique()->count();
    }

    /** Keeps the rows of the shifts that are OPEN ('=') or no longer OPEN ('<>'), that is counted or closed. */
    private static function byCount(Builder $query, string $shiftId, string $operator): Builder
    {
        return $query->join('shifts as h', 'h.id', '=', $shiftId)->where('h.status', $operator, 'OPEN');
    }

    /**
     * Per kategori: net line amounts of completed sales minus return amounts, by the product's category
     * today; adds up to net sales (subtotal − discount = Σ net_amount, INV-02).
     *
     * @return list<array{category: string, amount: int}>
     */
    public function categories(): array
    {
        $sold = $this->sales()->where('s.status', 'COMPLETED')->join('sale_lines as l', 'l.sale_id', '=', 's.id')->join('products as p', 'p.id', '=', 'l.product_id')
            ->groupBy('p.category_id')->selectRaw('p.category_id AS id, sum(l.net_amount) AS amount')->pluck('amount', 'id');
        $returned = $this->returns()->join('sale_return_lines as rl', 'rl.sale_return_id', '=', 'r.id')->join('sale_lines as l', 'l.id', '=', 'rl.sale_line_id')
            ->join('products as p', 'p.id', '=', 'l.product_id')->groupBy('p.category_id')->selectRaw('p.category_id AS id, sum(rl.amount) AS amount')->pluck('amount', 'id');
        $names = DB::table('categories')->whereIn('id', $sold->keys()->merge($returned->keys())->filter()->all())->pluck('name', 'id');

        return $sold->keys()->merge($returned->keys())->unique()
            ->map(fn ($id) => ['category' => $id === null || $id === '' ? 'Tanpa kategori' : (string) $names[$id], 'amount' => (int) ($sold[$id] ?? 0) - (int) ($returned[$id] ?? 0)])
            ->sortByDesc('amount')->values()->all();
    }

    /**
     * Net sales per hour (WIB) of a single day, or per business date: sales by their time, returns by theirs.
     *
     * @return array<string, int> bucket => net
     */
    public function trend(bool $hourly): array
    {
        $bucket = $hourly ? "to_char(%s AT TIME ZONE 'Asia/Jakarta', 'HH24')" : "to_char(%s, 'YYYY-MM-DD')";
        $sales = $this->sales()->where('s.status', 'COMPLETED')
            ->selectRaw(sprintf($bucket, $hourly ? 's.created_at' : 's.business_date').' AS b, sum(s.grand_total) AS amount')->groupBy('b')->pluck('amount', 'b');
        $returns = $this->returns()
            ->selectRaw(sprintf($bucket, $hourly ? 'r.created_at' : 'r.business_date').' AS b, sum(r.refund_amount) AS amount')->groupBy('b')->pluck('amount', 'b');
        $out = [];
        foreach ($sales->keys()->merge($returns->keys())->unique()->sort() as $b) {
            $out[$b] = (int) ($sales[$b] ?? 0) - (int) ($returns[$b] ?? 0);
        }

        return $out;
    }

    /**
     * Produk terlaris: sold quantities and net amounts minus returned ones, by product.
     *
     * @return list<array{productId: int, code: string, name: string, photo: ?string, unit: string, qtyMilli: int, amount: int}>
     */
    public function products(?int $limit = null): array
    {
        $sold = $this->sales()->where('s.status', 'COMPLETED')->join('sale_lines as l', 'l.sale_id', '=', 's.id')
            ->groupBy('l.product_id')->selectRaw('l.product_id AS id, sum(l.qty_milli) AS qty, sum(l.net_amount) AS amount')->get()->keyBy('id');
        $returned = $this->returns()->join('sale_return_lines as rl', 'rl.sale_return_id', '=', 'r.id')->join('sale_lines as l', 'l.id', '=', 'rl.sale_line_id')
            ->groupBy('l.product_id')->selectRaw('l.product_id AS id, sum(rl.qty_milli) AS qty, sum(rl.amount) AS amount')->get()->keyBy('id');
        $ids = $sold->keys()->merge($returned->keys())->unique()->all();
        $products = DB::table('products as p')->join('units as u', 'u.id', '=', 'p.unit_id')->whereIn('p.id', $ids)
            ->get(['p.id', 'p.code', 'p.name', 'p.photo_sha256', 'u.code as unit'])->keyBy('id');

        $rows = collect($ids)->map(fn ($id) => [
            'productId' => (int) $id, 'code' => $products[$id]->code, 'name' => $products[$id]->name, 'photo' => $products[$id]->photo_sha256, 'unit' => $products[$id]->unit,
            'qtyMilli' => (int) ($sold[$id]->qty ?? 0) - (int) ($returned[$id]->qty ?? 0),
            'amount' => (int) ($sold[$id]->amount ?? 0) - (int) ($returned[$id]->amount ?? 0),
        ])->sortBy([['amount', 'desc'], ['qtyMilli', 'desc'], ['name', 'asc']])->values();

        return ($limit === null ? $rows : $rows->take($limit))->all();
    }

    /**
     * HPP and laba kotor (costing only): costs of completed sale lines minus the cost portions of
     * restocked return lines; lines without cost are counted, never estimated.
     *
     * @return array{cost: int, profit: int, missingLines: int, missingProducts: int}
     */
    public function costing(): array
    {
        $sold = $this->sales()->where('s.status', 'COMPLETED')->join('sale_lines as l', 'l.sale_id', '=', 's.id')
            ->selectRaw('coalesce(sum(l.cost_amount), 0) AS cost, count(*) FILTER (WHERE l.cost_missing) AS missing, count(DISTINCT l.product_id) FILTER (WHERE l.cost_missing) AS missing_products')->first();
        $restocked = (int) $this->returns()->join('sale_return_lines as rl', 'rl.sale_return_id', '=', 'r.id')->where('rl.restock', true)->sum('rl.cost_amount');
        $cost = (int) $sold->cost - $restocked;

        return ['cost' => $cost, 'profit' => $this->summary()['net'] - $cost, 'missingLines' => (int) $sold->missing, 'missingProducts' => (int) $sold->missing_products];
    }

    /**
     * Laba kotor per product (costing only): net amount, cost and missing-cost lines, by product.
     *
     * @return array<int, array{cost: int, missing: int}>
     */
    public function productCosts(): array
    {
        $sold = $this->sales()->where('s.status', 'COMPLETED')->join('sale_lines as l', 'l.sale_id', '=', 's.id')
            ->groupBy('l.product_id')->selectRaw('l.product_id AS id, sum(l.cost_amount) AS cost, count(*) FILTER (WHERE l.cost_missing) AS missing')->get()->keyBy('id');
        $restocked = $this->returns()->join('sale_return_lines as rl', 'rl.sale_return_id', '=', 'r.id')->join('sale_lines as l', 'l.id', '=', 'rl.sale_line_id')
            ->where('rl.restock', true)->groupBy('l.product_id')->selectRaw('l.product_id AS id, sum(rl.cost_amount) AS cost')->pluck('cost', 'id');
        $out = [];
        foreach ($sold->keys()->merge($restocked->keys())->unique() as $id) {
            $out[(int) $id] = ['cost' => (int) ($sold[$id]->cost ?? 0) - (int) ($restocked[$id] ?? 0), 'missing' => (int) ($sold[$id]->missing ?? 0)];
        }

        return $out;
    }

    /**
     * Selisih kas: Σ differences of shifts closed in the period (BR-09), and how many need a look. A recount never
     * hides the first count (KASIR-GAP-009, owner decision 2026-12-13): `first` is Σ of the first counts'
     * differences, `recounted` the shifts recounted after a first count that did not match, and `shifts` counts
     * a shift whose final or first count did not match.
     *
     * @return array{total: int, first: int, shifts: int, recounted: int, closed: int}
     */
    public function cashDifference(): array
    {
        $row = $this->closedShifts()
            ->selectRaw('coalesce(sum(h.difference), 0) AS total, coalesce(sum(c1.counted_cash - c1.expected_cash), 0) AS first, count(*) AS closed')
            ->selectRaw('count(*) FILTER (WHERE h.difference <> 0 OR '.self::RECOUNTED_SQL.') AS shifts')
            ->selectRaw('count(*) FILTER (WHERE '.self::RECOUNTED_SQL.') AS recounted')
            ->first();

        return ['total' => (int) $row->total, 'first' => (int) $row->first, 'shifts' => (int) $row->shifts, 'recounted' => (int) $row->recounted, 'closed' => (int) $row->closed];
    }

    /** A shift recounted after a first count that did not match its expected cash (KASIR-GAP-009); needs `c1`. */
    public const RECOUNTED_SQL = '(c1.counted_cash <> c1.expected_cash AND EXISTS (SELECT 1 FROM shift_counts c2 WHERE c2.shift_id = h.id AND c2.seq > 1))';

    /** Shifts closed in the period, as `h`, with their first count as `c1`. */
    public function closedShifts()
    {
        return DB::table('shifts as h')->leftJoin('shift_counts as c1', fn ($j) => $j->on('c1.shift_id', '=', 'h.id')->where('c1.seq', '=', 1))
            ->whereIn('h.outlet_id', $this->outlets)->where('h.status', 'CLOSED')
            ->whereRaw("(h.closed_at AT TIME ZONE 'Asia/Jakarta')::date BETWEEN ?::date AND ?::date", [$this->from, $this->to])
            ->when($this->until, fn ($b, $u) => $b->where('h.closed_at', '<=', $u));
    }

    private function sales(): Builder
    {
        return DB::table('sales as s')->whereIn('s.outlet_id', $this->outlets)->whereBetween('s.business_date', [$this->from, $this->to])
            ->when($this->until, fn ($b, $u) => $b->where('s.created_at', '<=', $u));
    }

    private function returns(): Builder
    {
        return DB::table('sale_returns as r')->whereIn('r.outlet_id', $this->outlets)->whereBetween('r.business_date', [$this->from, $this->to])
            ->when($this->until, fn ($b, $u) => $b->where('r.created_at', '<=', $u));
    }
}
