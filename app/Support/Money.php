<?php

namespace App\Support;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Whole-rupiah arithmetic (BR-01, docs/03 §8). Values are PHP ints; every
 * product or quotient goes through brick/math so nothing overflows or uses
 * floating point. round() is HALF_UP, which rounds halves away from zero.
 */
final class Money
{
    /**
     * The largest amount any money input takes (docs/03 §12, KASIR-DEF-009): a price, a cost, a payment, a
     * discount, the opening float and cash in or out. One limit, so whatever one screen saves, every other accepts.
     */
    public const MAX = 999_999_999;

    /** round(a × b ÷ c) with exact integers. */
    public static function mulDiv(int $a, int $b, int $c): int
    {
        if ($c === 0) {
            throw new InvalidArgumentException('Division by zero.');
        }

        return BigRational::of(BigInteger::of($a)->multipliedBy($b))
            ->dividedBy($c)
            ->toScale(0, RoundingMode::HalfUp)
            ->toBigDecimal()
            ->toInt();
    }

    /** Line amount for a quantity in thousandths and a unit price (BR-03). */
    public static function lineAmount(int $qtyMilli, int $unitPrice): int
    {
        return self::mulDiv($qtyMilli, $unitPrice, 1000);
    }

    /** round(amount × basisPoints ÷ 10000), e.g. 12,5 % = 1250 (BR-04). */
    public static function percent(int $amount, int $basisPoints): int
    {
        return self::mulDiv($amount, $basisPoints, 10000);
    }

    /**
     * Allocate $total in proportion to $weights (BR-04): each part gets the
     * floor of its exact share; leftover rupiah go one by one to the largest
     * fractional parts, ties to the earlier index.
     *
     * @param  list<int>  $weights  non-negative
     * @return list<int>
     */
    public static function allocate(int $total, array $weights): array
    {
        if ($total < 0) {
            throw new InvalidArgumentException('Total must not be negative.');
        }

        $sum = array_sum($weights);
        if ($weights === [] || $sum <= 0) {
            return array_map(fn () => 0, $weights);
        }

        $parts = [];
        $remainders = [];
        foreach ($weights as $i => $w) {
            if ($w < 0) {
                throw new InvalidArgumentException('Weights must not be negative.');
            }
            $product = BigInteger::of($total)->multipliedBy($w);
            $parts[$i] = $product->quotient($sum)->toInt();
            $remainders[$i] = $product->remainder($sum)->toInt();
        }

        $left = $total - array_sum($parts);
        $order = array_keys($remainders);
        usort($order, fn (int $x, int $y) => $remainders[$y] <=> $remainders[$x] ?: $x <=> $y);
        foreach ($order as $i) {
            if ($left <= 0) {
                break;
            }
            $parts[$i]++;
            $left--;
        }

        return array_values($parts);
    }

    /** Parse Indonesian money input: "1.250.000", "Rp 12.500", "12500". */
    public static function parse(string $input): int
    {
        $s = trim(str_replace(["\u{00A0}", ' '], '', $input));
        $negative = str_starts_with($s, '-');
        $s = ltrim($s, '-');
        $s = preg_replace('/^Rp/i', '', $s) ?? '';
        if (! preg_match('/^(\d{1,3}(\.\d{3})+|\d+)$/', $s)) {
            throw new InvalidArgumentException('Invalid money input.');
        }
        $value = (int) str_replace('.', '', $s);

        return $negative ? -$value : $value;
    }

    /** "Rp 12.500" with a non-breaking space; negatives "-Rp 5.000" (04 §10.4). */
    public static function format(int $amount): string
    {
        $sign = $amount < 0 ? '-' : '';

        return $sign."Rp\u{00A0}".number_format(abs($amount), 0, ',', '.');
    }
}
