<?php

namespace App\Http\Controllers\Sales;

use App\Support\OutletContext;
use App\Support\Sales\SaleVoid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** sales.void (SALE-VOID, C-02): JSON command; a Kasir passes the approval token from SCR-APPROVAL. */
class SaleVoidController
{
    public function __invoke(Request $request, OutletContext $context, string $number): JsonResponse
    {
        $sale = SaleController::find($number, $context->id());
        abort_if($sale === null, 404);
        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'reason' => ['required', Rule::in(SaleVoid::REASONS)],
            'note' => ['nullable', 'string', 'max:200'],
            'approval_token' => ['nullable', 'string', 'max:128'],
        ], ['reason.*' => 'Pilih alasan pembatalan.']);

        $result = SaleVoid::run($request->user(), $context->current(), $sale, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
