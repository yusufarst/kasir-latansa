<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Maps every failure to the contract: JSON requests get the error envelope
 * with codes from contracts/actions.json; page requests get the Indonesian
 * error page (SCR-ERROR) with the request ID as reference (RC-07).
 */
final class ErrorRenderer
{
    private const PAGE_STATUSES = [403, 404, 419, 429, 500, 503];

    public static function respond(Response $response, Throwable $e, Request $request): Response
    {
        if ($e instanceof ApiError) {
            return $response;
        }

        $status = $response->getStatusCode();
        if (self::isLockTimeout($e)) {
            $status = 503;
            $code = 'BUSY';
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return self::json($e, $status, $response, $code ?? null);
        }

        if (! in_array($status, self::PAGE_STATUSES, true) || ($status === 500 && config('app.debug'))) {
            return $response;
        }

        return Inertia::render('errors/show', [
            'status' => $status,
            'busy' => ($code ?? null) === 'BUSY',
            'retryAfter' => is_numeric($response->headers->get('Retry-After')) ? (int) $response->headers->get('Retry-After') : null,
            'reference' => app()->bound('request-id') ? app('request-id') : null,
        ])->toResponse($request)->setStatusCode($status);
    }

    private static function json(Throwable $e, int $status, Response $response, ?string $code): JsonResponse
    {
        if ($e instanceof ValidationException) {
            return ApiError::envelope('VALIDATION', 'Periksa isian yang ditandai.', fields: $e->errors(), status: 422);
        }

        $code ??= match ($status) {
            401, 419 => 'SESSION_EXPIRED',
            403 => 'FORBIDDEN',
            404, 405 => 'NOT_FOUND',
            429 => 'RATE_LIMITED',
            503 => 'MAINTENANCE',
            default => 'SERVER_ERROR',
        };

        $params = [];
        if ($code === 'RATE_LIMITED') {
            $params['detik'] = (int) ($response->headers->get('Retry-After') ?? 60);
        }

        return ApiError::envelope($code, ApiError::message($code, $params), status: $code === 'SESSION_EXPIRED' ? $status : null);
    }

    public static function isLockTimeout(Throwable $e): bool
    {
        while ($e) {
            if ($e instanceof QueryException && in_array($e->getCode(), ['55P03', '57014'], true)) {
                return true;
            }
            $e = $e->getPrevious();
        }

        return false;
    }
}
