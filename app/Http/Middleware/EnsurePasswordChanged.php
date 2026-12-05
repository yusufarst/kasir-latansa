<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** A temporary password must be replaced before any other page (CAP-01, FT-AUTH-02). */
class EnsurePasswordChanged
{
    private const ALLOWED = ['password.required.edit', 'password.required.update', 'logout'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->must_change_password && ! in_array($request->route()?->getName(), self::ALLOWED, true)) {
            return $request->expectsJson()
                ? response()->json(['error' => ['code' => 'FORBIDDEN', 'message' => 'Buat kata sandi baru dulu.']], 403)
                : redirect()->route('password.required.edit');
        }

        return $next($request);
    }
}
