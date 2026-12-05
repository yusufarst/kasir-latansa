<?php

namespace App\Http\Middleware;

use App\Support\Permissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies a route's contract permission string exactly as written in
 * contracts/actions.json ("a|b", "a+b", "approval:x"). Usage: perm:<string>.
 */
class RequirePermission
{
    public function handle(Request $request, Closure $next, string $expression): Response
    {
        if (! Permissions::allows($request->user(), $expression)) {
            abort(403);
        }

        return $next($request);
    }
}
