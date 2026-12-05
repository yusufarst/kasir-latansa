<?php

namespace App\Http\Controllers\Settings;

use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\Sessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** SCR-ACCOUNT password change; other sessions end and this one is renewed. */
class PasswordController extends Controller
{
    use PasswordValidationRules;

    public function edit(): Response
    {
        return Inertia::render('settings/password');
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => $this->currentPasswordRules(),
            'password' => $this->passwordRules(),
        ]);

        $user = $request->user();
        $user->forceFill(['password' => $data['password'], 'updated_by' => $user->id])->save();
        Audit::record('auth.password_changed', $user, [], $user->username);
        Sessions::renewAfterCredentialChange($request);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Kata sandi diganti.']);

        return back();
    }
}
