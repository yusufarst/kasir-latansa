<?php

namespace App\Http\Controllers\Settings;

use App\Support\Audit;
use App\Support\Permissions;
use App\Support\Tx;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** SCR-ACCOUNT, PIN persetujuan (ACC-PIN, BR-25): 6 digits, confirmed, not trivial; password required. */
class PinController
{
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/pin', ['hasPin' => $request->user()->hasPin()]);
    }

    public function update(Request $request): RedirectResponse
    {
        $pin = Permissions::contract()['approvals']['pin'];
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'pin' => ['required', 'string', "regex:/^\\d{{$pin['digits']}}$/", 'confirmed', Rule::notIn($pin['rejected'])],
        ], [
            'pin.regex' => "PIN harus {$pin['digits']} angka.",
            'pin.not_in' => 'PIN ini terlalu mudah ditebak. Pilih angka lain.',
            'pin.confirmed' => 'Ulangi PIN tidak sama.',
        ]);

        $hash = Hash::make((string) $request->input('pin')); // outside the transaction

        Tx::run(function () use ($request, $hash): void {
            $user = $request->user();
            $user->forceFill([
                'pin_hash' => $hash,
                'pin_failed_attempts' => 0,
                'pin_locked_until' => null,
                'updated_by' => $user->id,
            ])->save();
            Audit::record('user.pin_changed', $user, [], $user->username);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => 'PIN disimpan.']);

        return back();
    }
}
