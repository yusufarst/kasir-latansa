<?php

namespace App\Http\Middleware;

use App\Support\ApiError;
use App\Support\Backup\Recovery\RecoveryControl;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The maintenance switch of a recovery (docs/09 §9 step 6). While `control/recovery.json` says
 * maintenance is on, every request except the progress page, the health check and static assets is
 * refused: pages go to the progress page, forms and JSON calls get 503 MAINTENANCE, so no transaction
 * can start while the database is being replaced. It reads the control file, never the database or
 * the session, which a recovery replaces. A file that cannot be read keeps the switch on.
 */
class RecoveryMaintenance
{
    private const PATHS = ['up', 'pemulihan', 'version', 'favicon.svg', 'favicon.ico', 'robots.txt'];

    private const PREFIXES = ['build/', 'media/brand/', 'fonts/'];

    public function handle(Request $request, Closure $next): Response
    {
        if (RecoveryControl::maintenance() === null || $this->allowed($request)) {
            if ($request->is('up') && RecoveryControl::maintenance() !== null) {
                // Healthy while it serves the progress page: the container must stay in rotation.
                return response('Pemulihan data sedang berjalan.', 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
            }

            return $next($request);
        }

        $headers = ['Retry-After' => '30', 'Cache-Control' => 'no-store'];
        if ($request->header('X-Inertia')) {
            return response('', 409, $headers + ['X-Inertia-Location' => route('recovery.status', absolute: false)]);
        }
        if ($request->expectsJson() || ! $request->isMethodSafe()) {
            return ApiError::envelope('MAINTENANCE', 'Sedang memulihkan data. Coba lagi sebentar.', status: 503)->withHeaders($headers);
        }

        return redirect()->route('recovery.status')->withHeaders($headers);
    }

    private function allowed(Request $request): bool
    {
        $path = ltrim($request->path(), '/');
        if (in_array($path, self::PATHS, true)) {
            return true;
        }
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
