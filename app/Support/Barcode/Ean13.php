<?php

namespace App\Support\Barcode;

use InvalidArgumentException;

/**
 * EAN-13 and UPC-A (the same bars: UPC-A is EAN-13 with a leading zero) as module strings, quiet zones
 * not included. Only digit strings with a correct check digit qualify; anything else is printed as Code 128.
 */
final class Ean13
{
    private const L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];

    private const G = ['0100111', '0110011', '0011011', '0100001', '0011101', '0111001', '0000101', '0010001', '0001001', '0010111'];

    private const R = ['1110010', '1100110', '1101100', '1000010', '1011100', '1001110', '1010000', '1000100', '1001000', '1110100'];

    /** Parity of the left half by the first digit (L or G per position). */
    private const PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

    public const MODULES = 95;

    /** True for 13 digits whose last digit is the GS1 check digit of the first 12. */
    public static function isEan13(string $code): bool
    {
        return preg_match('/^\d{13}$/', $code) === 1 && self::check(substr($code, 0, 12)) === (int) $code[12];
    }

    /** True for 12 digits whose last digit is the check digit of the first 11 (UPC-A). */
    public static function isUpcA(string $code): bool
    {
        return preg_match('/^\d{12}$/', $code) === 1 && self::isEan13('0'.$code);
    }

    /** GS1 check digit of a digit string (the data without its check digit). */
    public static function check(string $digits): int
    {
        $sum = 0;
        $length = strlen($digits);
        for ($i = 0; $i < $length; $i++) {
            // From the right of the data the weights alternate 3, 1, 3, 1…
            $sum += (int) $digits[$i] * ((($length - $i) % 2) === 1 ? 3 : 1);
        }

        return (10 - $sum % 10) % 10;
    }

    /** The 95 modules of an EAN-13 (or of a UPC-A written with its leading zero). */
    public static function bits(string $code): string
    {
        if (! self::isEan13($code)) {
            throw new InvalidArgumentException('Not a valid EAN-13.');
        }
        $parity = self::PARITY[(int) $code[0]];
        $out = '101';
        for ($i = 0; $i < 6; $i++) {
            $digit = (int) $code[$i + 1];
            $out .= $parity[$i] === 'L' ? self::L[$digit] : self::G[$digit];
        }
        $out .= '01010';
        for ($i = 7; $i < 13; $i++) {
            $out .= self::R[(int) $code[$i]];
        }

        return $out.'101';
    }
}
