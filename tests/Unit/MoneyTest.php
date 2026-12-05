<?php

use App\Support\Money;
use App\Support\Qty;

/*
 * UT-MONEY-01 (base): exact integer arithmetic for money (rupiah) and quantities (thousandths),
 * HALF_UP away from zero, largest-remainder allocation. The same vectors run in Vitest against
 * lib/money.ts so the browser and the server agree (tests/js/money.test.ts).
 */

$vectors = json_decode((string) file_get_contents(__DIR__.'/../fixtures/money-vectors.json'), true, flags: JSON_THROW_ON_ERROR);

describe('UT-MONEY-01', function () use ($vectors) {
    it('rounds mulDiv HALF_UP away from zero', function (int $a, int $b, int $c, int $expected) {
        expect(Money::mulDiv($a, $b, $c))->toBe($expected);
    })->with($vectors['mulDiv']);

    it('rejects division by zero', function () {
        expect(fn () => Money::mulDiv(1, 1, 0))->toThrow(InvalidArgumentException::class);
    });

    it('computes line amounts from thousandths', function (int $qty, int $price, int $expected) {
        expect(Money::lineAmount($qty, $price))->toBe($expected);
    })->with($vectors['lineAmount']);

    it('computes percentages in basis points', function (int $amount, int $bp, int $expected) {
        expect(Money::percent($amount, $bp))->toBe($expected);
    })->with($vectors['percent']);

    it('allocates by largest remainder and keeps the total', function (int $total, array $weights, array $expected) {
        $parts = Money::allocate($total, $weights);
        expect($parts)->toBe($expected)->and(array_sum($parts))->toBe($total);
    })->with($vectors['allocate']);

    it('parses Indonesian money input', function (string $input, ?int $expected) {
        if ($expected === null) {
            expect(fn () => Money::parse($input))->toThrow(InvalidArgumentException::class);
        } else {
            expect(Money::parse($input))->toBe($expected);
        }
    })->with($vectors['parseMoney']);

    it('formats rupiah with a non-breaking space', function (int $amount, string $expected) {
        expect(Money::format($amount))->toBe($expected);
    })->with($vectors['formatMoney']);

    it('parses quantities with a comma or dot decimal and no thousand separators', function (string $input, bool $decimal, ?int $expected) {
        if ($expected === null) {
            expect(fn () => Qty::parse($input, $decimal))->toThrow(InvalidArgumentException::class);
        } else {
            expect(Qty::parse($input, $decimal))->toBe($expected);
        }
    })->with($vectors['parseQty']);

    it('formats quantities without trailing zeros', function (int $milli, string $expected) {
        expect(Qty::format($milli))->toBe($expected);
    })->with($vectors['formatQty']);

    it('never uses floating point in money and quantity code', function () {
        foreach (['app/Support/Money.php', 'app/Support/Qty.php'] as $file) {
            $code = preg_replace('#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents(base_path($file)));
            expect($code)->not->toMatch('/\(float\)|floatval|round\(|\bfloor\(|\bceil\(/');
        }
    });
});
