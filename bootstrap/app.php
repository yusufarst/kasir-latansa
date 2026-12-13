<?php

use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureOwnerTwoFactor;
use App\Http\Middleware\EnsurePasswordChanged;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PreviewOrigin;
use App\Http\Middleware\RecoveryMaintenance;
use App\Http\Middleware\RequestId;
use App\Http\Middleware\RequireCurrentSchema;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\ResolveOutlet;
use App\Http\Middleware\SecurityHeaders;
use App\Support\ApiError;
use App\Support\ErrorRenderer;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // COMMON-STANDARD §3.6 order: RequestId → SecurityHeaders → session and
        // authentication → EnsureActiveUser → EnsurePasswordChanged → EnsureOwnerTwoFactor (D-10) → scope →
        // HandleInertiaRequests.
        // PreviewOrigin first: the preview Codespace's public origin, before anything builds a URL (REV-14).
        $middleware->prepend([PreviewOrigin::class, RequestId::class, SecurityHeaders::class, RecoveryMaintenance::class, RequireCurrentSchema::class]);
        $middleware->encryptCookies(except: ['sidebar_state']);
        $middleware->trustProxies(at: array_filter(explode(',', (string) env('TRUSTED_PROXIES', ''))) ?: null);

        $middleware->web(append: [
            EnsureActiveUser::class,
            EnsurePasswordChanged::class,
            EnsureOwnerTwoFactor::class,
            ResolveOutlet::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias(['perm' => RequirePermission::class]);
        // Laravel's own priority list stays (session, authentication, throttle, then SubstituteBindings): ours goes
        // in right after authentication, so the active account, the outlet and the permission are checked before
        // any record is looked up (a missing id answers like an existing one, KASIR-DEF-011) and before the
        // throttle, which counts per user across routes and so never counts a refused request.
        foreach ([EnsureActiveUser::class, EnsurePasswordChanged::class, EnsureOwnerTwoFactor::class, ResolveOutlet::class, RequirePermission::class] as $ours) {
            $middleware->prependToPriorityList(ThrottleRequests::class, $ours);
        }

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('landing'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport([ApiError::class]);
        // Secrets are never flashed back into a session, whatever refuses the request (KASIR-DEF-010): the
        // recovery code (RCV-START) and the two-factor codes, the approval PIN and its confirmation, an approval
        // token; Laravel already keeps the passwords out.
        $exceptions->dontFlash(['code', 'recovery_code', 'pin', 'pin_confirmation', 'approval_token']);
        $exceptions->respond(fn (Response $response, Throwable $e, Request $request) => ErrorRenderer::respond($response, $e, $request));
    })->create();
