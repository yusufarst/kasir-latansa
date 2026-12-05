<?php

namespace App\Http\Controllers\Stock;

use App\Support\OutletContext;
use App\Support\Stock\StockCount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** stock.counts.lines.upsert and stock.counts.lines.destroy (C-07): JSON commands of the count sheet. */
class StockCountLineController
{
    public function upsert(Request $request, OutletContext $context, int $count): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'product_id' => ['required', 'integer', 'min:1'],
            'counted_qty_milli' => ['required', 'integer', 'min:0', 'max:'.StockCount::MAX_QTY_MILLI],
            'version' => ['nullable', 'integer', 'min:1'],
        ], ['counted_qty_milli.*' => 'Jumlah tidak valid.']);

        $result = StockCount::upsert($request->user(), $outlet, $count, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    public function destroy(Request $request, OutletContext $context, int $count, int $line): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $input = $request->validate(['client_uuid' => ['required', 'uuid']]);
        $result = StockCount::remove($request->user(), $outlet, $count, $line, $input['client_uuid']);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
