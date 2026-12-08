<?php

namespace App\Support\Search;

use App\Models\User;
use App\Support\BusinessTime;
use App\Support\OutletContext;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * Dokumen stok group of Pencarian Cepat (docs/04 §5.3): TB, BK and SO numbers of the active outlet
 * (R1), posted or cancelled, with stock.view. An exact number ranks first. Never shows costs.
 */
final class StockDocumentSearch implements SearchGroup
{
    private const TYPES = ['TB' => 'Penerimaan', 'BK' => 'Pengeluaran', 'SO' => 'Hitung stok'];

    public function allowed(User $user): bool
    {
        return Permissions::has($user, 'stock.view');
    }

    public function search(User $user, string $q): array
    {
        $outletId = app(OutletContext::class)->id();
        $empty = ['key' => 'documents', 'label' => 'Dokumen stok', 'total' => 0, 'items' => [], 'more' => null];
        if ($outletId === null) {
            return $empty;
        }
        $query = DB::table('stock_documents as d')
            ->where('d.outlet_id', $outletId)->where('d.status', '<>', 'DRAFT')->whereIn('d.type', array_keys(self::TYPES))
            ->whereRaw('upper(d.number) like upper(?)', [SearchRegistry::like($q)]);
        $total = (clone $query)->count();
        if ($total === 0) {
            return $empty;
        }

        $items = $query->orderByRaw('(upper(d.number) = upper(?)) desc', [$q])->orderByDesc('d.id')->limit(5)
            ->get(['d.id', 'd.type', 'd.number', 'd.status', 'd.business_date'])
            ->map(fn ($d) => [
                'id' => (string) $d->id,
                'title' => $d->number.($d->status === 'POSTED' ? '' : ' (dibatalkan)'),
                'subtitle' => self::TYPES[$d->type].' · '.BusinessTime::formatDate($d->business_date),
                'href' => route('stock.documents.show', $d->number),
            ])->all();

        return ['key' => 'documents', 'label' => 'Dokumen stok', 'total' => $total, 'items' => $items, 'more' => null];
    }
}
