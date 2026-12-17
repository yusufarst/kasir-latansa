<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * D-10 (owner decision 2026-12-13): an Owner must use two-step verification. While the flag KASIR_OWNER_2FA is on,
 * an Owner without confirmed 2FA reaches only the Keamanan page and what turning it on needs (password confirmation,
 * the Fortify enable, QR, confirm and recovery-code routes) or signs out; every other page leads to Keamanan, and
 * an Owner cannot turn 2FA off. Other roles keep 2FA optional.
 */
class EnsureOwnerTwoFactor
{
    /** What an Owner without 2FA may still reach. */
    public const ALLOWED = [
        'two-factor.show', 'two-factor.enable', 'two-factor.confirm', 'two-factor.qr-code', 'two-factor.recovery-codes',
        'two-factor.regenerate-recovery-codes', 'password.confirm', 'password.confirm.store', 'logout',
        'password.required.edit', 'password.required.update', 'version',
    ];

    public const MESSAGE = 'Owner wajib memakai verifikasi dua langkah. Aktifkan di halaman Keamanan.';

    public static function required(?object $user): bool
    {
        return $user !== null && method_exists($user, 'isOwner') && $user->isOwner() && Permissions::flagOn('KASIR_OWNER_2FA');
    }

    public static function pending(?object $user): bool
    {
        return self::required($user) && ($user->two_factor_confirmed_at ?? null) === null;
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! self::required($user)) {
            return $next($request);
        }
        $route = $request->route()?->getName();
        if ($route === 'two-factor.disable') {
            return $this->refuse($request, 'Owner wajib memakai verifikasi dua langkah. Verifikasi ini tidak bisa dinonaktifkan.');
        }
        if ($user->two_factor_confirmed_at === null && ! in_array($route, self::ALLOWED, true)) {
            return $this->refuse($request, self::MESSAGE);
        }

        return $next($request);
    }

    private function refuse(Request $request, string $message): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => $message]], 403);
        }

        return $request->isMethod('GET') ? redirect()->route('two-factor.show') : back()->withErrors(['form' => $message]);
    }
}
