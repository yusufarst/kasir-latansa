<?php

namespace App\Support;

use App\Support\Database\PostgresConcurrencyErrorDetector;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector;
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
        if (self::isBusy($e)) {
            // A form that hit a lock or statement timeout, or a deadlock that outlived its retries,
            // keeps its input and its client_uuid: the cashier resubmits the same key (RC-07).
            if (! $request->isMethodSafe() && ! ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return (new ApiError('BUSY'))->render($request);
            }
            $status = 503;
            $code = 'BUSY';
        }

        if (self::isCheckViolation($e)) {
            // KASIR-DEF-005: a CHECK constraint refused the write (23514). The transaction rolled back, so nothing
            // changed; the person gets an actionable message instead of a server error (the cause is still logged).
            if (! ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return (new ApiError('DATA_CHECK'))->render($request);
            }
            $status = 409;
            $code = 'DATA_CHECK';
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

    /** A CHECK constraint violation (23514) anywhere in the exception chain. */
    public static function isCheckViolation(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (PostgresConcurrencyErrorDetector::sqlState($current) === '23514') {
                return true;
            }
        }

        return false;
    }

    /**
     * BUSY (docs/03 §5): lock_timeout (55P03), statement_timeout (57014), or a deadlock or
     * serialization failure that is still failing after Tx's bounded retries.
     */
    public static function isBusy(Throwable $e): bool
    {
        if (app(ConcurrencyErrorDetector::class)->causedByConcurrencyError($e)) {
            return true;
        }
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if (in_array(PostgresConcurrencyErrorDetector::sqlState($current), ['55P03', '57014'], true)) {
                return true;
            }
        }

        return false;
    }
}
