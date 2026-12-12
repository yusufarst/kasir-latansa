<?php

namespace App\Http\Controllers\Auth;

use App\Concerns\PasswordValidationRules;
use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\Sessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** SCR-PWD-REQUIRED: replaces a temporary password before any other page. */
class RequiredPasswordController extends Controller
{
    use PasswordValidationRules;

    public function edit(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->must_change_password) {
            return redirect()->route('landing');
        }

        return Inertia::render('auth/required-password');
    }

    /**
     * Only a user who must replace a temporary password may use this form: it asks for no current
     * password, so anyone else changes theirs on the profile security page.
     */
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->must_change_password, 403);

        $data = $request->validate(['password' => $this->passwordRules()]);

        if (Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages(['password' => 'Gunakan kata sandi yang berbeda dari kata sandi sementara.']);
        }

        $user->forceFill([
            'password' => $data['password'],
            'must_change_password' => false,
            'updated_by' => $user->id,
        ])->save();
        Audit::record('auth.password_changed', $user, ['temporary' => true], $user->username);
        Sessions::renewAfterCredentialChange($request);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Kata sandi diperbarui.']);

        return redirect()->route('landing');
    }
}
