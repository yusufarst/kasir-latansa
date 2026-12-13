<?php

namespace App\Support\Reports;

use App\Enums\Role;
use App\Models\User;
use App\Support\Backup\BackupStatus;
use App\Support\Permissions;
use App\Support\Shifts\ShiftCash;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Beranda data (SCR-HOME, docs/03 §9): the Owner's executive composition (W-12) and the Admin
 * Operasional's operational composition (W-12A). Figures come from Metrics, so they equal the
 * reports for the same period and scope (FT-RPT-02); queue counts use the filters of the lists they
 * open. Bounded aggregates only: the query count does not grow with the number of sales.
 */
final class Dashboard
{
    /** The periods of the original three buttons; DateRange::PRESETS and `custom` are accepted too (VS16-B). */
    public const PERIODS = ['today' => 1, '7d' => 7, '30d' => 30];

    /** @param  list<int>  $outlets */
    public function __construct(private User $user, private array $outlets, private CarbonImmutable $now) {}

    /** @param  ?array{field: string, message: string}  $rangeError */
    public function executive(DateRange $range, ?array $rangeError = null): array
    {
        [$from, $to, $bFrom, $bTo] = [$range->from, $range->to, $range->baselineFrom, $range->baselineTo];
        $current = new Metrics($this->outlets, $from, $to);
        $baseline = new Metrics($this->outlets, $bFrom, $bTo, $range->baselineUntil);
        $sum = $current->summary();
        $base = $baseline->summary();
        $cash = $current->cashDifference();
        $baseCash = $baseline->cashDifference();
        $hasBase = $base['transactions'] > 0 || $base['returns'] > 0;
        $costing = Permissions::flagOn('KASIR_COSTING') && Permissions::has($this->user, 'reports.costing');

        return [
            'composition' => 'executive',
            'period' => ['key' => $range->key, 'from' => $from, 'to' => $to, 'baselineFrom' => $bFrom, 'baselineTo' => $bTo],
            'range' => $range->toArray() + ['error' => $rangeError],
            'kpis' => [
                'net' => ['value' => $sum['net'], 'baseline' => $hasBase ? $base['net'] : null],
                'transactions' => ['value' => $sum['transactions'], 'baseline' => $hasBase ? $base['transactions'] : null],
                'average' => ['value' => $sum['average'], 'baseline' => $base['transactions'] > 0 ? $base['average'] : null],
                'cash' => ['value' => $cash['total'], 'baseline' => $baseCash['closed'] > 0 ? $baseCash['total'] : null, 'closed' => $cash['closed'],
                    'first' => $cash['first'], 'recounted' => $cash['recounted']],
                'gross' => ['value' => $sum['gross'], 'baseline' => $hasBase ? $base['gross'] : null],
                'discount' => ['value' => $sum['discount'], 'baseline' => $hasBase ? $base['discount'] : null],
                'returns' => ['value' => $sum['returns'], 'baseline' => $hasBase ? $base['returns'] : null],
            ],
            'summary' => $sum,
            'trend' => $this->trend($range, $current, $baseline),
            'mix' => ['payments' => $current->payments(), 'categories' => $current->categories()],
            'top' => $current->products(5),
            'attention' => $this->attention($from, $to, $sum['voided'], $cash),
            'openShifts' => $this->openShifts(),
            'recent' => Permissions::has($this->user, 'sales.view_all') ? DB::table('sales as s')->join('users as u', 'u.id', '=', 's.user_id')
                ->whereIn('s.outlet_id', $this->outlets)->where('s.status', 'COMPLETED')->orderByDesc('s.id')->limit(5)
                ->get(['s.number', 's.grand_total as total', 's.created_at as at', 'u.name as cashier'])
                ->map(fn ($r) => ['number' => $r->number, 'total' => (int) $r->total, 'at' => $r->at, 'cashier' => $r->cashier])->all() : [],
            'costing' => $costing ? $current->costing() + ['baseline' => $hasBase ? $baseline->costing() : null] : null,
            'stock' => $this->stockHealth($costing),
            'can' => $this->can(),
            'setup' => $this->setup(),
        ];
    }

    public function operational(): array
    {
        $today = $this->now->toDateString();
        $metrics = new Metrics($this->outlets, $today, $today);
        $queues = array_values(array_filter([
            $this->countsWaiting(),
            ...$this->stockQueues('negative'),
            ...$this->stockQueues('low'),
            $this->productQueue('noprice'),
            $this->productQueue('nophoto'),
            $this->cashQueue($today, $today, $metrics->cashDifference()),
            $this->voidsQueue($today, $today, $metrics->summary()['voided']),
        ]));

        return [
            'composition' => 'operational',
            'date' => $today,
            'queues' => $queues,
            'openShifts' => $this->openShifts(),
            'documents' => Permissions::has($this->user, 'stock.view') ? DB::table('stock_documents')->whereIn('outlet_id', $this->outlets)
                ->where('status', 'POSTED')->orderByDesc('posted_at')->orderByDesc('id')->limit(5)
                ->get(['type', 'number', 'business_date', 'posted_at', 'supplier_name', 'reason'])
                ->map(fn ($d) => ['type' => $d->type, 'number' => $d->number, 'date' => $d->business_date, 'at' => $d->posted_at, 'supplier' => $d->supplier_name, 'reason' => $d->reason])->all() : [],
            'can' => $this->can(),
            'setup' => $this->setup(),
        ];
    }

    /**
     * Net sales per bucket of the range and of its baseline, aligned by position (docs/DASHBOARD-DATA-CONTRACTS.md
     * §4). `value` is null for a bucket that has not started yet; `final` is false for the bucket still running.
     */
    private function trend(DateRange $range, Metrics $current, Metrics $baseline): array
    {
        $today = $this->now->toDateString();
        if ($range->granularity === 'hour') {
            $isToday = $range->from === $today;
            $hour = $isToday ? (int) $this->now->format('G') : 23;
            $cur = $current->trend(true);
            $base = (new Metrics($this->outlets, $range->baselineFrom, $range->baselineFrom))->trend(true); // the whole comparison day
            $points = [];
            for ($h = 0; $h <= 23; $h++) {
                $key = sprintf('%02d', $h);
                $points[] = ['label' => $key.':00', 'value' => $h <= $hour ? ($cur[$key] ?? 0) : null, 'baseline' => $base[$key] ?? 0, 'final' => ! $isToday || $h < $hour];
            }

            return ['unit' => 'hour', 'points' => $points];
        }
        $cur = $current->trend(false);
        $base = $baseline->trend(false);
        if ($range->granularity === 'month') {
            $month = fn (array $days) => array_reduce(array_keys($days), function ($carry, $d) use ($days) {
                $carry[substr($d, 0, 7)] = ($carry[substr($d, 0, 7)] ?? 0) + $days[$d];

                return $carry;
            }, []);
            [$cur, $base] = [$month($cur), $month($base)];
            $start = CarbonImmutable::parse($range->from)->startOfMonth();
            $bStart = CarbonImmutable::parse($range->baselineFrom)->startOfMonth();
            $count = (int) $start->diffInMonths(CarbonImmutable::parse($range->to)->startOfMonth()) + 1;
            $points = [];
            for ($i = 0; $i < $count; $i++) {
                $m = $start->addMonthsNoOverflow($i)->format('Y-m');
                $b = $bStart->addMonthsNoOverflow($i)->format('Y-m');
                $points[] = ['label' => $m, 'value' => $cur[$m] ?? 0, 'baseline' => $b <= substr($range->baselineTo, 0, 7) ? ($base[$b] ?? 0) : null, 'final' => $m < substr($today, 0, 7)];
            }

            return ['unit' => 'month', 'points' => $points];
        }
        $points = [];
        for ($i = 0; $i < $range->days(); $i++) {
            $d = CarbonImmutable::parse($range->from)->addDays($i)->toDateString();
            $b = CarbonImmutable::parse($range->baselineFrom)->addDays($i)->toDateString();
            $points[] = ['label' => $d, 'value' => $cur[$d] ?? 0, 'baseline' => $b <= $range->baselineTo ? ($base[$b] ?? 0) : null, 'final' => $d < $today];
        }

        return ['unit' => 'day', 'points' => $points];
    }

    /**
     * Stock health of the outlets in scope (stock.view), counted with the stock list's base and filters
     * (StockController): tracked products that are active or still hold stock; `empty` qty = 0, `negative`
     * qty < 0, `low` active with a minimum and qty ≤ minimum (it includes empty and negative ones, as the list
     * filter does). `inStock` is the share with qty > 0. The stock value at moving-average cost (Σ positive
     * balances) is for costing viewers only (R7, R8). Each count opens its list (`drilldown`).
     */
    private function stockHealth(bool $costing): ?array
    {
        if (! Permissions::has($this->user, 'stock.view')) {
            return null;
        }
        $row = DB::table('products as p')->crossJoin('outlets as o')->whereIn('o.id', $this->outlets)
            ->leftJoin('stock_balances as sb', fn ($j) => $j->on('sb.product_id', '=', 'p.id')->whereColumn('sb.outlet_id', 'o.id'))
            ->where('p.track_stock', true)
            ->where(fn ($w) => $w->where('p.is_active', true)->orWhere('sb.qty_milli', '<>', 0))
            ->selectRaw('count(*) AS tracked,
                count(*) FILTER (WHERE coalesce(sb.qty_milli, 0) = 0) AS empty,
                count(*) FILTER (WHERE coalesce(sb.qty_milli, 0) < 0) AS negative,
                count(*) FILTER (WHERE p.is_active AND p.min_stock_milli > 0 AND coalesce(sb.qty_milli, 0) <= p.min_stock_milli) AS low')->first();
        $tracked = (int) $row->tracked;
        $empty = (int) $row->empty;
        $negative = (int) $row->negative;

        return [
            'tracked' => $tracked, 'empty' => $empty, 'negative' => $negative, 'low' => (int) $row->low,
            'inStock' => ['numerator' => $tracked - $empty - $negative, 'denominator' => $tracked],
            'value' => $costing ? (int) DB::table('stock_balances')->whereIn('outlet_id', $this->outlets)->where('qty_milli', '>', 0)->sum('value') : null,
            'drilldown' => ['route' => 'stock.index', 'filters' => ['low', 'empty', 'negative']],
        ];
    }

    /** Perlu perhatian, most serious first; each item carries the count its target list shows. */
    private function attention(string $from, string $to, int $voided, array $cash): array
    {
        return array_values(array_filter([
            $this->backupQueue(),
            $this->cashQueue($from, $to, $cash),
            ...$this->stockQueues('negative'),
            $this->voidsQueue($from, $to, $voided),
            ...$this->stockQueues('low'),
            $this->countsWaiting(),
            $this->productQueue('noprice'),
            $this->noPinQueue(),
        ]));
    }

    /**
     * HOME-ATTN-BACKUP (docs/09 §6.4, §11): the warnings of Backup & Pemulihan in one item, for the holder of
     * backup.manage only, read from BackupStatus so both screens always agree; it opens Backup & Pemulihan.
     */
    private function backupQueue(): ?array
    {
        if (! Permissions::has($this->user, 'backup.manage')) {
            return null;
        }
        $warnings = (new BackupStatus)->summary()['warnings'];

        return $warnings === [] ? null : ['id' => 'HOME-ATTN-BACKUP', 'count' => count($warnings), 'warnings' => $warnings, 'route' => 'admin.backup.index', 'params' => []];
    }

    /** HOME-ATTN-CASH: shifts whose final or first count did not match (KASIR-GAP-009), and how many were recounted. */
    private function cashQueue(string $from, string $to, array $cash): ?array
    {
        if ($cash['shifts'] === 0 || ! Permissions::has($this->user, 'shift.manage')) {
            return null;
        }
        $single = $cash['shifts'] === 1 ? (new Metrics($this->outlets, $from, $to))->closedShifts()
            ->whereRaw('(h.difference <> 0 OR '.Metrics::RECOUNTED_SQL.')')->value('h.id') : null;

        return ['id' => 'HOME-ATTN-CASH', 'count' => $cash['shifts'], 'total' => $cash['total'], 'recounted' => $cash['recounted'],
            'route' => $single ? 'shifts.show' : 'shifts.index', 'params' => $single ? ['shift' => (int) $single] : ['status' => 'CLOSED', 'from' => $from, 'to' => $to]];
    }

    private function voidsQueue(string $from, string $to, int $voided): ?array
    {
        return $voided > 0 && Permissions::has($this->user, 'reports.view')
            ? ['id' => 'HOME-ATTN-VOIDS', 'count' => $voided, 'route' => 'reports.index', 'params' => ['tab' => 'returns', 'from' => $from, 'to' => $to]]
            : null;
    }

    /** One item per outlet in scope, counted with the stock list's filter (StockController). */
    private function stockQueues(string $filter): array
    {
        if (! Permissions::has($this->user, 'stock.view')) {
            return [];
        }
        $rows = DB::table('products as p')
            ->crossJoin('outlets as o')->whereIn('o.id', $this->outlets)
            ->leftJoin('stock_balances as sb', fn ($j) => $j->on('sb.product_id', '=', 'p.id')->whereColumn('sb.outlet_id', 'o.id'))
            ->where('p.track_stock', true)
            ->where(fn ($w) => $w->where('p.is_active', true)->orWhere('sb.qty_milli', '<>', 0))
            ->when($filter === 'low', fn ($b) => $b->where('p.is_active', true)->where('p.min_stock_milli', '>', 0)->whereRaw('coalesce(sb.qty_milli, 0) <= p.min_stock_milli'))
            ->when($filter === 'negative', fn ($b) => $b->where('sb.qty_milli', '<', 0))
            ->groupBy('o.id', 'o.name')->selectRaw('o.id, o.name, count(*) AS n')->get();

        return $rows->map(fn ($r) => ['id' => $filter === 'low' ? 'HOME-ATTN-LOW' : 'HOME-ATTN-NEG', 'count' => (int) $r->n, 'outlet' => count($this->outlets) > 1 ? $r->name : null,
            'route' => 'stock.index', 'params' => ['filter' => $filter]])->all();
    }

    /** Active sellable products without a price or a photo, counted like the product list filter. */
    private function productQueue(string $filter): ?array
    {
        $perm = $filter === 'noprice' ? 'products.view' : 'products.manage';
        if (! Permissions::has($this->user, $perm)) {
            return null;
        }
        $n = DB::table('products')->where('is_active', true)->where('is_sellable', true)
            ->when($filter === 'noprice', fn ($b) => $b->where('price', 0), fn ($b) => $b->whereNull('photo_sha256'))->count();

        return $n === 0 ? null : ['id' => $filter === 'noprice' ? 'HOME-ATTN-UNPRICED' : 'HOME-OPS-NOPHOTO', 'count' => $n,
            'route' => 'products.index', 'params' => ['status' => 'active', 'sellable' => 1, $filter => 1]];
    }

    /** HOME-ATTN-NOPIN: active approvers (approvals.give) who have not created a PIN yet; opens the users list with that filter. */
    private function noPinQueue(): ?array
    {
        if (! Permissions::has($this->user, 'users.manage')) {
            return null;
        }
        $roles = array_values(array_filter(array_column(Role::cases(), 'value'), fn ($r) => in_array('approvals.give', Permissions::forRole($r), true)));
        $n = DB::table('users')->where('is_active', true)->whereIn('role', $roles)->whereNull('pin_hash')->count();

        return $n === 0 ? null : ['id' => 'HOME-ATTN-NOPIN', 'count' => $n, 'route' => 'admin.users.index', 'params' => ['nopin' => 1]];
    }

    /**
     * HOME-SETUP (CAP-49, UXD-16): the setup checklist, only the items this user can act on. `done` comes from real
     * data; the scanner and printer test lives on the device, so its `done` is null and the browser decides.
     * Hrefs are relative URLs; an item whose route does not exist yet is left out.
     *
     * @return list<array{key: string, label: string, hint: string, done: bool|null, href: string, extra: array{label: string, href: string}|null}>
     */
    private function setup(): array
    {
        $user = $this->user;
        $items = [];
        if (Permissions::has($user, 'settings.manage')) {
            $items[] = ['key' => 'outlet', 'label' => 'Outlet & struk', 'hint' => 'Isi alamat, telepon dan teks struk.', 'href' => $this->url('admin.outlet.edit'),
                'done' => ! DB::table('outlets')->whereIn('id', $this->outlets)->whereRaw("btrim(coalesce(address, '')) = ''")->exists(), 'extra' => null];
        }
        if (Permissions::has($user, 'users.manage')) {
            $items[] = ['key' => 'users', 'label' => 'Pengguna', 'hint' => 'Tambahkan kasir dan atur PIN penyetuju.', 'href' => $this->url('admin.users.index'),
                'done' => DB::table('users as u')->join('user_outlets as uo', 'uo.user_id', '=', 'u.id')->whereIn('uo.outlet_id', $this->outlets)
                    ->where('u.is_active', true)->where('u.role', 'cashier')->exists(), 'extra' => null];
        }
        if (Permissions::has($user, 'products.manage')) {
            $import = Permissions::has($user, 'products.import') && Route::has('products.import.create') ? $this->url('products.import.create') : null;
            $items[] = ['key' => 'products', 'label' => 'Produk', 'hint' => 'Tambah produk dengan harga jual.', 'href' => $this->url('products.create'),
                'done' => DB::table('products')->where('is_active', true)->where('is_sellable', true)->where('price', '>', 0)->exists(),
                'extra' => $import ? ['label' => 'Impor dari Excel', 'href' => $import] : null];
        }
        if (Permissions::has($user, 'stock.receive')) {
            $items[] = ['key' => 'stock', 'label' => 'Stok awal', 'hint' => 'Catat penerimaan barang pertama.', 'href' => $this->url('stock.receive.create'),
                'done' => DB::table('stock_documents')->whereIn('outlet_id', $this->outlets)->where('status', 'POSTED')->exists(), 'extra' => null];
        }
        $items[] = ['key' => 'device', 'label' => 'Tes scanner & printer', 'hint' => 'Coba scanner dan cetak struk uji di perangkat ini.', 'href' => $this->url('device.test'),
            'done' => null, 'extra' => null];

        return array_values(array_filter($items, fn ($i) => $i['href'] !== null));
    }

    private function url(string $route): ?string
    {
        return Route::has($route) ? route($route, [], false) : null;
    }

    /** Count drafts older than an hour; the oldest one opens. */
    private function countsWaiting(): ?array
    {
        if (! Permissions::has($this->user, 'stock.count')) {
            return null;
        }
        $drafts = DB::table('stock_documents')->whereIn('outlet_id', $this->outlets)->where('type', 'SO')->where('status', 'DRAFT')
            ->where('created_at', '<=', $this->now->subHour()->utc())->orderBy('id')->pluck('id');

        return $drafts->isEmpty() ? null : ['id' => 'HOME-ATTN-COUNT', 'count' => $drafts->count(), 'route' => $drafts->count() === 1 ? 'stock.counts.show' : 'stock.counts.index',
            'params' => $drafts->count() === 1 ? ['count' => (int) $drafts->first()] : ['status' => 'DRAFT']];
    }

    /** Shift berjalan: open and counted shifts in scope with their expected cash so far (BR-09). */
    private function openShifts(): array
    {
        if (! Permissions::has($this->user, 'shift.manage')) {
            return [];
        }

        return DB::table('shifts as h')->join('users as u', 'u.id', '=', 'h.user_id')->join('outlets as o', 'o.id', '=', 'h.outlet_id')
            ->whereIn('h.outlet_id', $this->outlets)->whereIn('h.status', ['OPEN', 'COUNTED'])->orderBy('h.opened_at')->limit(20)
            ->get(['h.id', 'h.user_id', 'h.status', 'h.opened_at', 'u.name as cashier', 'o.name as outlet'])
            // BR-09: the count is blind, so the viewer's own open shift keeps its expected cash hidden until it is counted.
            ->map(fn ($h) => ['id' => (int) $h->id, 'status' => $h->status, 'openedAt' => $h->opened_at, 'cashier' => $h->cashier,
                'outlet' => count($this->outlets) > 1 ? $h->outlet : null,
                'expectedCash' => $h->status === 'OPEN' && (int) $h->user_id === $this->user->id ? null : ShiftCash::totals((int) $h->id)['expected_cash']])->all();
    }

    private function can(): array
    {
        $u = $this->user;

        return [
            'reports' => Permissions::has($u, 'reports.view'), 'sales' => Permissions::has($u, 'sales.view_all'), 'shifts' => Permissions::has($u, 'shift.manage'),
            'stock' => Permissions::has($u, 'stock.view'), 'receive' => Permissions::has($u, 'stock.receive'), 'issue' => Permissions::has($u, 'stock.issue'),
            'count' => Permissions::has($u, 'stock.count'), 'products' => Permissions::has($u, 'products.manage'),
        ];
    }
}
