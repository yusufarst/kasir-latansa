<?php

namespace App\Http\Controllers\Shifts;

use App\Models\Shift;
use App\Support\ApiError;
use App\Support\OutletContext;
use App\Support\Shifts\ShiftCash;
use App\Support\Shifts\ShiftSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-SHIFT-CLOSE (W-06): the blind count (C-13), resume (C-14) and close (C-15) of a shift, own
 * or, with shift.manage, another user's (R4). Commands are JSON for useCommit().
 */
class ShiftCloseController
{
    public function edit(Request $request, Shift $shift, OutletContext $context): Response
    {
        $this->authorize($request, $shift, $context);

        return Inertia::render('shifts/close', [
            'shift' => ShiftSummary::for($shift, $request->user()),
            'denominations' => [100000, 50000, 20000, 10000, 5000, 2000, 1000, 500, 200, 100],
        ]);
    }

    public function count(Request $request, Shift $shift, OutletContext $context): JsonResponse
    {
        $this->authorize($request, $shift, $context);
        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'counted_cash' => ['required', 'integer', 'min:0', 'max:999999999999'],
            'denominations' => ['nullable', 'array', 'max:12'],
            'denominations.*' => ['integer', 'min:0', 'max:100000'],
        ], ['counted_cash.*' => 'Isi total uang di laci dengan angka Rp0 atau lebih.']);
        $result = ShiftCash::count($request->user(), $shift, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    public function resume(Request $request, Shift $shift, OutletContext $context): JsonResponse
    {
        $this->authorize($request, $shift, $context);
        $input = $request->validate(['client_uuid' => ['required', 'uuid']]);
        $result = ShiftCash::resume($request->user(), $shift, $input['client_uuid']);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    public function close(Request $request, Shift $shift, OutletContext $context): JsonResponse
    {
        $this->authorize($request, $shift, $context);
        $input = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $result = ShiftCash::close($request->user(), $shift, $input);

        return response()->json($result->response + ['replayed' => $result->replayed]);
    }

    private function authorize(Request $request, Shift $shift, OutletContext $context): void
    {
        abort_unless($context->allows($shift->outlet_id), 404); // R1
        if (! ShiftCash::mayAct($request->user(), $shift)) {
            throw new ApiError('FORBIDDEN'); // R4
        }
    }
}
