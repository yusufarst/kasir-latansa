<?php

namespace App\Models\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * A PostgreSQL bytea column as a PHP binary string. PDO returns bytea as a stream, and binary
 * strings with NUL bytes do not bind safely as text, so writes use the hex input format.
 *
 * @implements CastsAttributes<string, string>
 */
class Bytea implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_resource($value)) {
            rewind($value);

            return (string) stream_get_contents($value);
        }
        if (is_string($value) && str_starts_with($value, '\\x')) {
            return (string) hex2bin(substr($value, 2));
        }

        return (string) $value;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value === null ? null : '\\x'.bin2hex((string) $value);
    }
}
