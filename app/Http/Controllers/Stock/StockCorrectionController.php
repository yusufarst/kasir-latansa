<?php

namespace App\Http\Controllers\Stock;

use App\Support\OutletContext;
use App\Support\Stock\StockCorrection;
use App\Support\Stock\StockCount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * stock.corrections.store (POS-LINE-CORRECT, C-10): the JSON command of the "Koreksi stok" dialog on a
 * flagged Kasir line. The route requires stock.count and stock.count_post; the quantity, value, number,
 * outlet and user are all decided by the server (CS-06).
 */
class StockCorrectionController
{
    public function __invoke(Request $request, OutletContext $context): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);

        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'product_id' => ['required', 'integer', 'min:1'],
            'counted_qty_milli' => ['required', 'integer', 'min:0', 'max:'.StockCount::MAX_QTY_MILLI],
        ], [
            'product_id.*' => 'Produk tidak ditemukan.',
            'counted_qty_milli.*' => 'Jumlah tidak valid.',
        ]);

        $result = StockCorrection::commit($request->user(), $outlet, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
