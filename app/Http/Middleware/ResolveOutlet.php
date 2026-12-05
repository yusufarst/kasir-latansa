<?php

namespace App\Http\Middleware;

use App\Support\OutletContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Scope step of COMMON-STANDARD §3.6: binds the acting outlet before HandleInertiaRequests. */
class ResolveOutlet
{
    public function __construct(private readonly OutletContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user) {
            $this->context->resolve($user, $request->session()->get('outlet_id'));
            $id = $this->context->id();
            if ($id !== null && $request->session()->get('outlet_id') !== $id) {
                $request->session()->put('outlet_id', $id);
            }
            if ($id !== null && $user->last_outlet_id !== $id) {
                $user->forceFill(['last_outlet_id' => $id])->saveQuietly();
            }
        }

        return $next($request);
    }
}
