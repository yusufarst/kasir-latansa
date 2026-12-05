<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * A contract error (contracts/actions.json "errors"): HTTP status and the
 * Indonesian message come from the contract; {placeholders} are filled from
 * $params. Rendered as the COMMON-STANDARD §3.3 error envelope.
 */
class ApiError extends RuntimeException
{
    /** @var array<string, array{http: int, msg: string}>|null */
    private static ?array $errors = null;

    /**
     * @param  array<string, string|int>  $params
     * @param  array<string, mixed>  $details
     * @param  array<string, string|list<string>>  $fields
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly array $params = [],
        public readonly array $details = [],
        public readonly array $fields = [],
    ) {
        parent::__construct(self::message($errorCode, $params));
    }

    /** @return array<string, array{http: int, msg: string}> */
    public static function catalog(): array
    {
        return self::$errors ??= json_decode(
            (string) file_get_contents(base_path('contracts/actions.json')),
            true,
            flags: JSON_THROW_ON_ERROR,
        )['errors'];
    }

    public static function status(string $code): int
    {
        return self::catalog()[$code]['http'] ?? 500;
    }

    /** @param  array<string, string|int>  $params */
    public static function message(string $code, array $params = []): string
    {
        $msg = self::catalog()[$code]['msg'] ?? self::catalog()['SERVER_ERROR']['msg'];
        foreach ($params as $key => $value) {
            $msg = str_replace('{'.$key.'}', (string) $value, $msg);
        }

        return $msg;
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>  $fields
     */
    public static function envelope(string $code, ?string $message = null, array $details = [], array $fields = [], ?int $status = null): JsonResponse
    {
        $body = ['code' => $code, 'message' => $message ?? self::message($code)];
        if ($details !== []) {
            $body['details'] = $details;
        }
        if ($fields !== []) {
            $body['fields'] = $fields;
        }
        if (app()->bound('request-id')) {
            $body['details']['reference'] = app('request-id');
        }

        return new JsonResponse(['error' => $body], $status ?? self::status($code));
    }

    public function render(Request $request): Response
    {
        if ($request->expectsJson()) {
            return self::envelope($this->errorCode, $this->getMessage(), $this->details, $this->fields);
        }

        if (in_array(self::status($this->errorCode), [403, 404], true)) {
            abort(self::status($this->errorCode));
        }

        // Inertia forms: keep the input and show the message (RC-02).
        return back()->withInput()->withErrors($this->fields ?: ['form' => $this->getMessage()]);
    }
}
