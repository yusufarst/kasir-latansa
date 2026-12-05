<?php

namespace App\Support;

/**
 * Temporary passwords handed over by an Owner (CAP-01, CAP-03): 10 characters from an alphabet
 * without look-alikes, shown once and never stored in plain text, logs or replay responses.
 */
final class TemporaryPassword
{
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyzACDEFGHJKLMNPQRTUVWXY346789';

    public static function generate(int $length = 10): string
    {
        $out = '';
        $max = strlen(self::ALPHABET) - 1;
        for ($i = 0; $i < $length; $i++) {
            $out .= self::ALPHABET[random_int(0, $max)];
        }

        return $out;
    }
}
