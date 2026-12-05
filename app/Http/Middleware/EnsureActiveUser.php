<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** A deactivated user's session ends on the next request (BR-24). */
class EnsureActiveUser
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ! $user->is_active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson()
                ? response()->json(['error' => ['code' => 'SESSION_EXPIRED', 'message' => __('Sesi berakhir. Muat ulang halaman, lalu masuk lagi.')]], 401)
                : redirect()->route('login');
        }

        return $next($request);
    }
}
