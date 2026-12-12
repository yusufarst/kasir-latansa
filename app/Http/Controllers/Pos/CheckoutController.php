<?php

namespace App\Http\Controllers\Pos;

use App\Support\Money;
use App\Support\OutletContext;
use App\Support\Sales\Checkout;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * pos.checkout and pos.checkout.status: the JSON command endpoint of useCommit() (docs/02, CS-05,
 * RC-01). Only the fields below are read; anything else in the request (prices, totals, costs, the
 * discount amount, user, outlet, status) is ignored, because the server computes it.
 */
class CheckoutController
{
    public function store(Request $request, OutletContext $context): JsonResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);

        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.product_id' => ['required', 'integer', 'min:1'],
            'lines.*.qty_milli' => ['required', 'integer', 'min:1', 'max:99999000'],
            'lines.*.expected_price' => ['required', 'integer', 'min:1', 'max:'.Money::MAX],
            'payments' => ['required', 'array', 'min:1', 'max:5'],
            'payments.*.payment_method_id' => ['required', 'integer', 'min:1'],
            'payments.*.amount' => ['nullable', 'integer', 'min:1', 'max:'.Money::MAX],
            'payments.*.tendered' => ['nullable', 'integer', 'min:1', 'max:'.Money::MAX],
            'payments.*.reference' => ['nullable', 'string', 'max:60'],
            // CAP-22: a transaction discount, `percent` in basis points (1250 = 12,5 %); the amount is the server's.
            'discount' => ['nullable', 'array'],
            'discount.type' => ['required_with:discount.value', Rule::in(['amount', 'percent'])],
            'discount.value' => ['required_with:discount.type', 'integer', 'min:1', 'max:'.Money::MAX],
            'approval_token' => ['nullable', 'string', 'max:128'],
        ], [
            'lines.required' => 'Keranjang masih kosong.',
            'lines.*.qty_milli.*' => 'Jumlah tidak valid.',
            'discount.type.*' => 'Jenis diskon tidak valid.',
            'discount.value.*' => 'Nilai diskon tidak valid.',
        ]);

        $result = Checkout::run($request->user(), $outlet, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    /** RC-01: recorded (with number and change) or not recorded yet; another user's key is not found. */
    public function status(Request $request, string $clientUuid): JsonResponse
    {
        abort_unless(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $clientUuid) === 1, 404);
        $key = DB::table('idempotency_keys')->where('key', $clientUuid)->first(['user_id', 'action', 'response']);
        if ($key === null) {
            // Not committed yet: the first request may still be in flight. The client resubmits the
            // same key, which waits for it and replays, and never makes a new one (docs/03 §6).
            return response()->json(['recorded' => false]);
        }
        abort_if((int) $key->user_id !== $request->user()->id || $key->action !== Checkout::ACTION, 404);

        return response()->json(['recorded' => true] + (json_decode((string) $key->response, true) ?? []));
    }
}
