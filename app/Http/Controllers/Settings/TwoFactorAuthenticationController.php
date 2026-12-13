<?php

namespace App\Http\Controllers\Settings;

use App\Http\Middleware\EnsureOwnerTwoFactor;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * SCR-ACCOUNT, Keamanan (ACC-NAV-2FA, D-10). The page loads after a password confirmation; the
 * Fortify routes (two-factor.enable, confirm, qr-code, recovery-codes, disable) do the work.
 */
class TwoFactorAuthenticationController
{
    public function show(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/two-factor', [
            'enabled' => $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null,
            'pending' => $user->two_factor_secret !== null && $user->two_factor_confirmed_at === null,
            'required' => EnsureOwnerTwoFactor::required($user),
        ]);
    }
}
