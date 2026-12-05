<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Quantities in thousandths of the base unit (BR-02): 1 pcs = 1000,
 * 0,25 m = 250. Input accepts one decimal separator (comma or dot), up to
 * three decimals and no thousand separators.
 */
final class Qty
{
    public const SCALE = 1000;

    public static function parse(string $input, bool $allowDecimal = true): int
    {
        $s = trim($input);
        if (! preg_match('/^(-?)(\d+)(?:[.,](\d{1,3}))?$/', $s, $m)) {
            throw new InvalidArgumentException('Invalid quantity input.');
        }
        $fraction = $m[3] ?? '';
        if (! $allowDecimal && $fraction !== '' && (int) $fraction !== 0) {
            throw new InvalidArgumentException('This unit accepts whole numbers only.');
        }
        $milli = (int) $m[2] * self::SCALE + (int) str_pad($fraction, 3, '0');

        return $m[1] === '-' ? -$milli : $milli;
    }

    public static function fromUnits(int $units): int
    {
        return $units * self::SCALE;
    }

    /** "1,25", "48" — no trailing zeros, comma decimal (COMMON-STANDARD §5.5). */
    public static function format(int $milli): string
    {
        $sign = $milli < 0 ? '-' : '';
        $abs = abs($milli);
        $whole = intdiv($abs, self::SCALE);
        $fraction = rtrim(str_pad((string) ($abs % self::SCALE), 3, '0', STR_PAD_LEFT), '0');

        return $sign.number_format($whole, 0, ',', '.').($fraction === '' ? '' : ','.$fraction);
    }

    public static function isWhole(int $milli): bool
    {
        return $milli % self::SCALE === 0;
    }
}
