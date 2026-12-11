<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * Preview Codespace only (REV-13, REV-14; docs/PREVIEW-GUIDE.md): the port forwarder reaches
 * `php artisan serve` as http://localhost:8000, so without this every absolute URL Laravel builds
 * (redirects, the intended URL after sign-in, asset tags) would send the browser to localhost.
 *
 * The public origin is configured explicitly (KASIR_PREVIEW_ORIGIN, written by post-create.sh from the
 * codespace's own name), never read from a forwarded header, so no proxy header is trusted for it. It is
 * ignored in production and when the value is not a plain https origin.
 */
class PreviewOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = self::origin();
        if ($origin !== null) {
            $host = (string) parse_url($origin, PHP_URL_HOST);
            $port = parse_url($origin, PHP_URL_PORT);
            $request->headers->set('host', $port === null ? $host : "$host:$port");
            $request->server->set('HTTP_HOST', $port === null ? $host : "$host:$port");
            $request->server->set('HTTPS', 'on');
            $request->server->set('SERVER_PORT', (string) ($port ?? 443));
            URL::forceRootUrl($origin);
            URL::forceScheme('https');
        }

        return $next($request);
    }

    /** The configured preview origin, or null when there is none, in production or when it is malformed. */
    public static function origin(): ?string
    {
        $origin = config('kasir.preview_origin');
        if (! is_string($origin) || $origin === '' || app()->isProduction()) {
            return null;
        }

        return preg_match('#^https://[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+(:[0-9]{1,5})?$#i', $origin) === 1
            ? $origin
            : null;
    }
}
