<?php

namespace App\Http\Controllers\Catalog;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Support\Catalog\CatalogVersion;
use App\Support\OutletContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * catalog.index and catalog.lookup (docs/04 §9.9, IS-07, docs/02 §4): the outlet's active catalog with
 * the catalog version and the latest stock movement as its ETag, and the server fallback for a scanned code.
 */
class CatalogController
{
    public function index(Request $request, OutletContext $outlet): JsonResponse
    {
        $version = CatalogVersion::current();
        // The catalog carries each product's stock, which the catalog version does not follow (it changes with
        // products only). The ETag therefore also names the latest stock movement: after a sale, return,
        // receipt, issue, count or correction the browser gets the new stock, never its cached copy. Both are
        // read before the data, so a 304 never serves data older than what its ETag names.
        $stockMark = (int) DB::table('stock_movements')->max('id');
        $etag = '"catalog-'.$version.'-'.$stockMark.'-'.$outlet->id().'"';
        if (in_array($etag, $request->getETags(), true)) {
            return response()->json(null, 304)->setEtag($etag);
        }

        $stock = DB::table('stock_balances')->where('outlet_id', $outlet->id())->pluck('qty_milli', 'product_id');
        $barcodes = ProductBarcode::query()->with('pack:id,name,factor_milli')->get(['product_id', 'pack_id', 'code'])->groupBy('product_id');
        $products = Product::query()->with(['unit:id,code,allows_decimal', 'packs' => fn ($q) => $q->where('is_active', true)])
            ->where('is_active', true)->orderByRaw('lower(name)')->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'code' => $p->code,
                'name' => $p->name,
                'categoryId' => $p->category_id,
                'unit' => $p->unit->code,
                'allowsDecimal' => $p->unit->allows_decimal,
                'price' => $p->price,
                'sellable' => $p->is_sellable,
                'trackStock' => $p->track_stock,
                'stockMilli' => (int) ($stock[$p->id] ?? 0),
                'photo' => $p->photo_sha256,
                'barcodes' => ($barcodes[$p->id] ?? collect())->map(fn ($b) => ['code' => $b->code, 'packId' => $b->pack_id])->values()->all(),
                'packs' => $p->packs->map(fn ($k) => ['id' => $k->id, 'name' => $k->name, 'factorMilli' => $k->factor_milli])->all(),
            ]);

        return response()->json(['version' => $version, 'products' => $products])->setEtag($etag)->header('Cache-Control', 'private, no-cache');
    }

    /** Exact barcode, then exact product code (BR-19); never fuzzy. */
    public function lookup(Request $request): JsonResponse
    {
        $code = trim((string) $request->query('code', ''));
        abort_if($code === '' || mb_strlen($code) > 64, 404);

        $barcode = ProductBarcode::query()->where('code', $code)->first();
        $product = $barcode?->product ?? Product::query()->whereRaw('lower(code) = lower(?)', [$code])->first();
        abort_if($product === null, 404);

        return response()->json([
            'product' => ['id' => $product->id, 'code' => $product->code, 'name' => $product->name, 'price' => $product->price, 'isActive' => $product->is_active, 'sellable' => $product->is_sellable],
            'packId' => $barcode?->pack_id,
            'match' => $barcode ? 'barcode' : 'code',
            'version' => CatalogVersion::current(),
        ]);
    }
}
