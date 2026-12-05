<?php

namespace App\Http\Controllers\Stock;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Support\OutletContext;
use App\Support\Permissions;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * stock.index (SCR-STOCK, W-09) and stock.items.show (SCR-STOCK-ITEM): the outlet's balances of
 * tracked products, numbered, with the status filters, and one product's stock card with its
 * ledger. Values and costs never show here (R8): only receiving screens and documents carry them.
 */
class StockController
{
    public const PER_PAGE = 25;

    public const LEDGER_PER_PAGE = 30;

    /** BR-30 / docs/03 §9: menipis = tracked, active, minimum > 0 and balance <= minimum. */
    private const FILTERS = ['low', 'negative', 'empty'];

    public function index(Request $request, OutletContext $outlet): Response|JsonResponse|RedirectResponse
    {
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 64);
        $page = max(1, (int) $request->query('page', 1));
        $filter = in_array($request->query('filter'), self::FILTERS, true) ? (string) $request->query('filter') : null;

        // STOCK-SEARCH: an exact barcode or product code opens the stock card (IS-07).
        $scanMiss = null;
        if ($q !== '' && $page === 1 && ! $request->wantsJson()) {
            $exact = ProductBarcode::query()->where('code', $q)->value('product_id')
                ?? Product::query()->whereRaw('lower(code) = lower(?)', [$q])->value('id');
            if ($exact !== null) {
                return redirect()->route('stock.items.show', $exact);
            }
            if ($request->boolean('scan')) {
                $scanMiss = $q;
            }
        }

        $base = $this->base($outlet->id());
        $query = (clone $base)
            ->when($q !== '', fn (Builder $b) => $b->where(fn (Builder $w) => $w
                ->whereRaw('lower(p.name) like lower(?)', [self::like($q)])
                ->orWhereRaw('lower(p.code) like lower(?)', [self::like($q)])))
            ->when($filter !== null, fn (Builder $b) => self::applyFilter($b, $filter));

        $total = (clone $query)->count();
        $rows = $query->orderByRaw('lower(p.name)')->orderBy('p.id')
            ->forPage($page, self::PER_PAGE)
            ->get(['p.id', 'p.code', 'p.name', 'p.photo_sha256', 'p.min_stock_milli', 'p.is_active', 'u.code as unit', DB::raw('coalesce(sb.qty_milli, 0) as qty_milli')]);

        $from = ($page - 1) * self::PER_PAGE + 1;
        $list = [
            'from' => $from,
            'total' => $total,
            'data' => $rows->map(fn ($r) => [
                'id' => (int) $r->id,
                'code' => $r->code,
                'name' => $r->name,
                'photo' => $r->photo_sha256,
                'unit' => $r->unit,
                'qtyMilli' => (int) $r->qty_milli,
                'minMilli' => (int) $r->min_stock_milli,
                'active' => (bool) $r->is_active,
                'state' => self::state((int) $r->qty_milli, (int) $r->min_stock_milli),
            ])->all(),
            'nextPage' => $from + $rows->count() - 1 < $total ? $page + 1 : null,
        ];

        if ($request->wantsJson()) {
            return response()->json($list);
        }

        $counts = [];
        foreach (self::FILTERS as $f) {
            $counts[$f] = self::applyFilter(clone $base, $f)->count();
        }

        return Inertia::render('stock/index', [
            'stock' => $list,
            'filters' => ['q' => $q, 'filter' => $filter],
            'counts' => $counts,
            'scanMiss' => $scanMiss,
            'outletName' => $outlet->current()?->name,
        ]);
    }

    public function item(Request $request, Product $product, OutletContext $outlet): Response|JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $balance = DB::table('stock_balances')->where('outlet_id', $outlet->id())->where('product_id', $product->id)->first(['qty_milli']);

        $query = DB::table('stock_movements as m')
            ->leftJoin('stock_documents as d', fn ($j) => $j->on('d.number', '=', 'm.document_number')->where('m.source_type', '=', 'stock_document_line'))
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.outlet_id', $outlet->id())->where('m.product_id', $product->id);
        $total = (clone $query)->count();
        $rows = $query->orderByDesc('m.id')->forPage($page, self::LEDGER_PER_PAGE)
            ->get(['m.id', 'm.type', 'm.qty_milli', 'm.qty_after_milli', 'm.document_number', 'm.source_type', 'm.created_at', 'u.name as user', 'd.type as doc_type']);

        $from = ($page - 1) * self::LEDGER_PER_PAGE + 1;
        $ledger = [
            'from' => $from,
            'total' => $total,
            'data' => $rows->map(fn ($r) => [
                'id' => (int) $r->id,
                'type' => $r->type,
                'qtyMilli' => (int) $r->qty_milli,
                'afterMilli' => (int) $r->qty_after_milli,
                'number' => $r->document_number,
                // ITEM-DOC: stock documents and sales (sale and void rows carry the sale number) open their page.
                'document' => $r->doc_type !== null,
                'sale' => $r->source_type === 'sale_line',
                'at' => $r->created_at,
                'user' => $r->user,
            ])->all(),
            'nextPage' => $from + $rows->count() - 1 < $total ? $page + 1 : null,
        ];

        if ($request->wantsJson()) {
            return response()->json($ledger);
        }

        $product->load('unit:id,code');
        $qty = (int) ($balance->qty_milli ?? 0);

        return Inertia::render('stock/item', [
            'product' => [
                'id' => $product->id,
                'code' => $product->code,
                'name' => $product->name,
                'photo' => $product->photo_sha256,
                'unit' => $product->unit->code,
                'trackStock' => $product->track_stock,
                'active' => $product->is_active,
                'qtyMilli' => $qty,
                'minMilli' => $product->min_stock_milli,
                'state' => self::state($qty, $product->min_stock_milli),
            ],
            'ledger' => $ledger,
            'can' => ['edit' => Permissions::has($request->user(), 'products.manage')],
            'outletName' => $outlet->current()?->name,
        ]);
    }

    /** Tracked products: active ones, and inactive ones still holding stock. */
    private function base(?int $outletId): Builder
    {
        return DB::table('products as p')
            ->join('units as u', 'u.id', '=', 'p.unit_id')
            ->leftJoin('stock_balances as sb', fn ($j) => $j->on('sb.product_id', '=', 'p.id')->where('sb.outlet_id', '=', $outletId))
            ->where('p.track_stock', true)
            ->where(fn (Builder $w) => $w->where('p.is_active', true)->orWhere('sb.qty_milli', '<>', 0));
    }

    private static function applyFilter(Builder $b, string $filter): Builder
    {
        return match ($filter) {
            'low' => $b->where('p.is_active', true)->where('p.min_stock_milli', '>', 0)->whereRaw('coalesce(sb.qty_milli, 0) <= p.min_stock_milli'),
            'negative' => $b->where('sb.qty_milli', '<', 0),
            default => $b->whereRaw('coalesce(sb.qty_milli, 0) = 0'),
        };
    }

    private static function state(int $qty, int $min): string
    {
        return match (true) {
            $qty < 0 => 'negative',
            $qty === 0 => 'empty',
            $min > 0 && $qty <= $min => 'low',
            default => 'ok',
        };
    }

    private static function like(string $q): string
    {
        return '%'.addcslashes($q, '%_\\').'%';
    }
}
