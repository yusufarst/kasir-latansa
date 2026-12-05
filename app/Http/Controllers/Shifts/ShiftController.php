<?php

namespace App\Http\Controllers\Shifts;

use App\Models\Shift;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\OutletContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** Shift open, commit C-12 (BR-08, BR-09): the partial unique index decides a second open. */
class ShiftController
{
    public function store(Request $request, OutletContext $context): RedirectResponse
    {
        $outlet = $context->current();
        abort_if($outlet === null, 404);
        $user = $request->user();

        $data = $request->validate([
            'opening_float' => ['required', 'integer', 'min:0', 'max:999999999'],
            'client_uuid' => ['required', 'uuid'],
        ], ['opening_float.*' => 'Isi modal awal dengan angka Rp0 atau lebih.']);

        try {
            $result = Commit::run($user, 'shifts.store', $data['client_uuid'], ['outlet_id' => $outlet->id, 'opening_float' => (int) $data['opening_float']], function () use ($user, $outlet, $data): CommitResult {
                $shift = Shift::query()->create([
                    'outlet_id' => $outlet->id,
                    'user_id' => $user->id,
                    'status' => 'OPEN',
                    'opening_float' => (int) $data['opening_float'],
                    'opened_at' => now(),
                    'business_date' => BusinessTime::date(),
                ]);
                Audit::record('shift.opened', $shift, ['opening_float' => $shift->opening_float], null, $outlet->id, $user);

                return new CommitResult(['shift_id' => $shift->id], 'shift', $shift->id);
            }, $outlet->id);
        } catch (UniqueConstraintViolationException) {
            throw new ApiError('SHIFT_ALREADY_OPEN');
        }

        Inertia::flash('toast', ['type' => $result->replayed ? 'info' : 'success', 'message' => 'Shift dibuka. Selamat berjualan.']);

        return redirect()->route('pos.index');
    }
}
