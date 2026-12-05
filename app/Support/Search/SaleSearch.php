<?php

namespace App\Support\Search;

use App\Models\User;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\OutletContext;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * Penjualan group of Pencarian Cepat (docs/04 §5.3): sale and return numbers of the active outlet (R1).
 * With sales.view_all every sale; a Kasir (pos.sell alone) finds only their own sales, plus any sale of
 * the outlet by its exact number, with or without dashes (R-VIEW). An exact number ranks first, and a
 * return (RT) opens the sale it belongs to. Shows totals and names only, never cost.
 */
final class SaleSearch implements SearchGroup
{
    public function allowed(User $user): bool
    {
        return Permissions::allows($user, 'pos.sell|sales.view_all');
    }

    public function search(User $user, string $q): array
    {
        $outletId = app(OutletContext::class)->id();
        $key = str_replace('-', '', mb_strtoupper($q));
        $empty = ['key' => 'sales', 'label' => 'Penjualan', 'total' => 0, 'items' => [], 'more' => null];
        if ($outletId === null || $key === '') {
            return $empty;
        }
        $like = SearchRegistry::like($key);
        $viewAll = Permissions::has($user, 'sales.view_all');

        $sales = DB::table('sales as s')->join('users as u', 'u.id', '=', 's.user_id')
            ->where('s.outlet_id', $outletId)
            ->whereRaw("replace(upper(s.number), '-', '') like ?", [$like])
            ->when(! $viewAll, fn ($b) => $b->where(fn ($w) => $w->where('s.user_id', $user->id)
                ->orWhereRaw("replace(upper(s.number), '-', '') = ?", [$key])));
        $returns = DB::table('sale_returns as r')->join('sales as s', 's.id', '=', 'r.sale_id')->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.outlet_id', $outletId)
            ->whereRaw("replace(upper(r.number), '-', '') like ?", [$like])
            ->when(! $viewAll, fn ($b) => $b->where(fn ($w) => $w->where('s.user_id', $user->id)
                ->orWhereRaw("replace(upper(r.number), '-', '') = ?", [$key])));
        $total = (clone $sales)->count() + (clone $returns)->count();
        if ($total === 0) {
            return $empty;
        }

        $items = collect();
        $sales->orderByRaw("(replace(upper(s.number), '-', '') = ?) desc", [$key])->orderByDesc('s.created_at')->orderByDesc('s.id')->limit(5)
            ->get(['s.id', 's.number', 's.status', 's.grand_total', 's.created_at', 'u.name as cashier'])
            ->each(fn ($s) => $items->push([
                'exact' => str_replace('-', '', mb_strtoupper($s->number)) === $key,
                'at' => $s->created_at,
                'item' => [
                    'id' => 's'.$s->id,
                    'title' => $s->number.($s->status === 'VOIDED' ? ' (dibatalkan)' : ''),
                    'subtitle' => Money::format((int) $s->grand_total).' · '.$s->cashier.' · '.BusinessTime::formatDateTime(new \DateTimeImmutable($s->created_at)),
                    'href' => route('sales.show', $s->number),
                ],
            ]));
        $returns->orderByRaw("(replace(upper(r.number), '-', '') = ?) desc", [$key])->orderByDesc('r.created_at')->orderByDesc('r.id')->limit(5)
            ->get(['r.id', 'r.number', 'r.refund_amount', 'r.created_at', 'u.name as cashier', 's.number as sale_number'])
            ->each(fn ($r) => $items->push([
                'exact' => str_replace('-', '', mb_strtoupper($r->number)) === $key,
                'at' => $r->created_at,
                'item' => [
                    'id' => 'r'.$r->id,
                    'title' => $r->number,
                    'subtitle' => 'Retur '.$r->sale_number.' · '.Money::format((int) $r->refund_amount).' · '.$r->cashier,
                    'href' => route('sales.show', $r->sale_number),
                ],
            ]));

        return [
            'key' => 'sales',
            'label' => 'Penjualan',
            'total' => $total,
            'items' => $items->sort(fn ($a, $b) => [$b['exact'], $b['at']] <=> [$a['exact'], $a['at']])->take(5)->pluck('item')->values()->all(),
            // The sales list has no text filter; a "Lihat semua" link would open the wrong list (contract gap).
            'more' => null,
        ];
    }
}
