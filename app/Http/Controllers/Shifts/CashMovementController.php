<?php

namespace App\Http\Controllers\Shifts;

use App\Models\Shift;
use App\Support\ApiError;
use App\Support\Money;
use App\Support\OutletContext;
use App\Support\Shifts\ShiftCash;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** shifts.cash-movements.store (SCR-CASHMOVE, CASH-SUBMIT, C-11): cash in or out of the own OPEN shift. */
class CashMovementController
{
    public function store(Request $request, Shift $shift, OutletContext $context): JsonResponse
    {
        abort_unless($context->allows($shift->outlet_id), 404);
        if ($shift->user_id !== $request->user()->id) {
            throw new ApiError('FORBIDDEN');
        }
        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'direction' => ['required', Rule::in(['in', 'out'])],
            'amount' => ['required', 'integer', 'min:1', 'max:'.Money::MAX],
            'reason' => ['required', Rule::in(ShiftCash::REASONS)],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'amount.*' => 'Isi jumlah lebih dari Rp0.',
            'reason.*' => 'Pilih alasan.',
        ]);

        $result = ShiftCash::move($request->user(), $shift, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }
}
