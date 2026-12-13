<?php

namespace App\Http\Controllers\Stock;

use App\Support\OutletContext;
use App\Support\Stock\ReceiptCancel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * stock.documents.cancel (DOC-CANCEL, C-18, KASIR-GAP-002): JSON command that cancels a posted receipt; an Admin
 * Operasional passes the Owner's approval token from SCR-APPROVAL. A document of another outlet is not found (R1).
 */
class ReceiptCancelController
{
    public function __invoke(Request $request, OutletContext $context, string $number): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $id = DB::table('stock_documents')->where('outlet_id', $outlet->id)->where('type', 'TB')->where('number', $number)->value('id');
        abort_if($id === null, 404);
        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'approval_token' => ['nullable', 'string', 'max:128'],
        ]);

        $result = ReceiptCancel::run($request->user(), $outlet, (int) $id, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
