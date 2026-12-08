<?php

namespace App\Http\Middleware;

use App\Support\Ops\PendingMigrations;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /up answers 503 while the image carries migrations the database lacks, or the database cannot be
 * read (docs/09 §5 step 8). The image never migrates on start, so a release merged before its
 * migration was authorized stays unhealthy and Traefik keeps routing to the previous container.
 */
class RequireCurrentSchema
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('up') && ! app(PendingMigrations::class)->isCurrent()) {
            return response('The database schema is not current for this release.', 503, ['Content-Type' => 'text/plain; charset=UTF-8', 'Retry-After' => '30']);
        }

        return $next($request);
    }
}
