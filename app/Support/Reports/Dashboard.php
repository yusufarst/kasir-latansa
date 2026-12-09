<?php

namespace App\Support\Reports;

use App\Enums\Role;
use App\Models\User;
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
    public const PERIODS = ['today' => 1, '7d' => 7, '30d' => 30];

    /** @param  list<int>  $outlets */
    public function __construct(private User $user, private array $outlets, private CarbonImmutable $now) {}

    public function executive(string $period): array
    {
        $days = self::PERIODS[$period];
        $today = $this->now->toDateString();
        $from = $this->now->subDays($days - 1)->toDateString();
        // Baseline (docs/03 §9): the preceding period of the same length; for today, yesterday up to now.
        [$bFrom, $bTo, $until] = $days === 1
            ? [$this->now->subDay()->toDateString(), $this->now->subDay()->toDateString(), $this->now->subDay()->utc()->toIso8601String()]
            : [$this->now->subDays(2 * $days - 1)->toDateString(), $this->now->subDays($days)->toDateString(), null];

        $current = new Metrics($this->outlets, $from, $today);
        $baseline = new Metrics($this->outlets, $bFrom, $bTo, $until);
        $sum = $current->summary();
        $base = $baseline->summary();
        $cash = $current->cashDifference();
        $baseCash = $baseline->cashDifference();
        $hasBase = $base['transactions'] > 0 || $base['returns'] > 0;
        $costing = Permissions::flagOn('KASIR_COSTING') && Permissions::has($this->user, 'reports.costing');

        return [
            'composition' => 'executive',
            'period' => ['key' => $period, 'from' => $from, 'to' => $today, 'baselineFrom' => $bFrom, 'baselineTo' => $bTo],
            'kpis' => [
                'net' => ['value' => $sum['net'], 'baseline' => $hasBase ? $base['net'] : null],
                'transactions' => ['value' => $sum['transactions'], 'baseline' => $hasBase ? $base['transactions'] : null],
                'average' => ['value' => $sum['average'], 'baseline' => $base['transactions'] > 0 ? $base['average'] : null],
                'cash' => ['value' => $cash['total'], 'baseline' => $baseCash['closed'] > 0 ? $baseCash['total'] : null, 'closed' => $cash['closed']],
            ],
            'summary' => $sum,
            'trend' => $this->trend($current, $baseline, $days, $from, $bFrom),
            'mix' => ['payments' => $current->payments(), 'categories' => $current->categories()],
            'top' => $current->products(5),
            'attention' => $this->attention($from, $today, $sum['voided'], $cash),
            'openShifts' => $this->openShifts(),
            'recent' => Permissions::has($this->user, 'sales.view_all') ? DB::table('sales as s')->join('users as u', 'u.id', '=', 's.user_id')
                ->whereIn('s.outlet_id', $this->outlets)->where('s.status', 'COMPLETED')->orderByDesc('s.id')->limit(5)
                ->get(['s.number', 's.grand_total as total', 's.created_at as at', 'u.name as cashier'])
                ->map(fn ($r) => ['number' => $r->number, 'total' => (int) $r->total, 'at' => $r->at, 'cashier' => $r->cashier])->all() : [],
            'costing' => $costing ? $current->costing() : null,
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

    private function trend(Metrics $current, Metrics $baseline, int $days, string $from, string $bFrom): array
    {
        if ($days === 1) {
            $hour = (int) $this->now->format('G');
            $cur = $current->trend(true);
            $base = (new Metrics($this->outlets, $bFrom, $bFrom))->trend(true); // the whole of yesterday as the comparison line
            $points = [];
            for ($h = 0; $h <= 23; $h++) {
                $key = sprintf('%02d', $h);
                $points[] = ['label' => $key.':00', 'value' => $h <= $hour ? ($cur[$key] ?? 0) : null, 'baseline' => $base[$key] ?? 0, 'final' => $h < $hour];
            }

            return ['unit' => 'hour', 'points' => $points];
        }
        $cur = $current->trend(false);
        $base = $baseline->trend(false);
        $points = [];
        for ($i = 0; $i < $days; $i++) {
            $d = CarbonImmutable::parse($from)->addDays($i)->toDateString();
            $b = CarbonImmutable::parse($bFrom)->addDays($i)->toDateString();
            $points[] = ['label' => $d, 'value' => $cur[$d] ?? 0, 'baseline' => $base[$b] ?? 0, 'final' => $i < $days - 1];
        }

        return ['unit' => 'day', 'points' => $points];
    }

    /** Perlu perhatian, most serious first; each item carries the count its target list shows. */
    private function attention(string $from, string $to, int $voided, array $cash): array
    {
        return array_values(array_filter([
            $this->cashQueue($from, $to, $cash),
            ...$this->stockQueues('negative'),
            $this->voidsQueue($from, $to, $voided),
            ...$this->stockQueues('low'),
            $this->countsWaiting(),
            $this->productQueue('noprice'),
            $this->noPinQueue(),
        ]));
    }

    private function cashQueue(string $from, string $to, array $cash): ?array
    {
        if ($cash['shifts'] === 0 || ! Permissions::has($this->user, 'shift.manage')) {
            return null;
        }
        $single = $cash['shifts'] === 1 ? DB::table('shifts')->whereIn('outlet_id', $this->outlets)->where('status', 'CLOSED')->where('difference', '<>', 0)
            ->whereRaw("(closed_at AT TIME ZONE 'Asia/Jakarta')::date BETWEEN ?::date AND ?::date", [$from, $to])->value('id') : null;

        return ['id' => 'HOME-ATTN-CASH', 'count' => $cash['shifts'], 'total' => $cash['total'],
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
