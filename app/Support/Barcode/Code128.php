<?php

namespace App\Support\Barcode;

use InvalidArgumentException;

/**
 * Code 128 encoder (ISO/IEC 15417) for printable ASCII (32-126), code sets B and C with the checksum.
 * No library: the pattern table is the standard one and tests/Unit/BarcodeTest.php pins known vectors.
 *
 * The symbol sequence is the shortest one: a small dynamic programme chooses between set B (one
 * character per symbol) and set C (two digits per symbol) so a run of digits such as the date and
 * the sequence of a sale number takes half the width. The output is a module string ('1' bar, '0' space),
 * quiet zones not included.
 */
final class Code128
{
    public const START_B = 104;

    public const START_C = 105;

    public const CODE_B = 100;

    public const CODE_C = 99;

    public const STOP = 106;

    /** Bar and space widths (bar first) of the symbol values 0-105; every row adds up to 11 modules. */
    private const PATTERNS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232',
    ];

    /** The stop pattern: 13 modules, ending in a two-module bar. */
    private const STOP_PATTERN = '2331112';

    /** True when every character can be written in sets B and C: printable ASCII, 1-80 characters. */
    public static function supports(string $text): bool
    {
        return $text !== '' && strlen($text) <= 80 && preg_match('/^[\x20-\x7E]+$/', $text) === 1;
    }

    /**
     * The symbol values of a text: start, data (with set switches), checksum. The stop symbol is added by bits().
     *
     * @return list<int>
     */
    public static function symbols(string $text): array
    {
        if (! self::supports($text)) {
            throw new InvalidArgumentException('Code 128 here encodes printable ASCII (1-80 characters).');
        }
        $n = strlen($text);
        $isDigit = static fn (int $i): bool => $i < $n && $text[$i] >= '0' && $text[$i] <= '9';

        // cost[i][set]: fewest symbols that encode the first i characters and leave the encoder in the set.
        $inf = PHP_INT_MAX >> 2;
        $cost = array_fill(0, $n + 1, ['B' => $inf, 'C' => $inf]);
        $from = array_fill(0, $n + 1, ['B' => null, 'C' => null]);
        $cost[0]['B'] = 1;
        $cost[0]['C'] = 1;
        for ($i = 0; $i <= $n; $i++) {
            // Switching sets at the same position, both ways, before the next character.
            if ($cost[$i]['B'] + 1 < $cost[$i]['C']) {
                $cost[$i]['C'] = $cost[$i]['B'] + 1;
                $from[$i]['C'] = [$i, 'B', self::CODE_C];
            }
            if ($cost[$i]['C'] + 1 < $cost[$i]['B']) {
                $cost[$i]['B'] = $cost[$i]['C'] + 1;
                $from[$i]['B'] = [$i, 'C', self::CODE_B];
            }
            if ($i === $n) {
                break;
            }
            if ($cost[$i]['B'] + 1 < $cost[$i + 1]['B']) {
                $cost[$i + 1]['B'] = $cost[$i]['B'] + 1;
                $from[$i + 1]['B'] = [$i, 'B', ord($text[$i]) - 32];
            }
            if ($isDigit($i) && $isDigit($i + 1) && $cost[$i]['C'] + 1 < $cost[$i + 2]['C']) {
                $cost[$i + 2]['C'] = $cost[$i]['C'] + 1;
                $from[$i + 2]['C'] = [$i, 'C', (int) substr($text, $i, 2)];
            }
        }

        $set = $cost[$n]['B'] <= $cost[$n]['C'] ? 'B' : 'C';
        $values = [];
        $i = $n;
        while ($from[$i][$set] !== null) {
            [$prevI, $prevSet, $value] = $from[$i][$set];
            $values[] = $value;
            $i = $prevI;
            $set = $prevSet;
        }
        $values = array_reverse($values);
        array_unshift($values, $set === 'C' ? self::START_C : self::START_B);

        $sum = $values[0];
        foreach (array_slice($values, 1) as $position => $value) {
            $sum += $value * ($position + 1);
        }
        $values[] = $sum % 103;

        return $values;
    }

    /** The module string of a text (bars and spaces, quiet zones excluded). */
    public static function bits(string $text): string
    {
        $out = '';
        foreach (self::symbols($text) as $value) {
            $out .= self::runs(self::PATTERNS[$value]);
        }

        return $out.self::runs(self::STOP_PATTERN);
    }

    /** Width in modules without quiet zones: 11 per symbol and 13 for the stop. */
    public static function modules(string $text): int
    {
        return 11 * count(self::symbols($text)) + 13;
    }

    /** @internal for tests: the standard table. @return list<string> */
    public static function patterns(): array
    {
        return [...self::PATTERNS, self::STOP_PATTERN];
    }

    /** '212222' becomes bar 2, space 1, bar 2, space 2, bar 2, space 2 as '11011001100'. */
    private static function runs(string $widths): string
    {
        $out = '';
        foreach (str_split($widths) as $i => $width) {
            $out .= str_repeat($i % 2 === 0 ? '1' : '0', (int) $width);
        }

        return $out;
    }
}
