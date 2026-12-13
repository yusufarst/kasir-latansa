<?php

use App\Support\Stock\StockLedger;
use App\Support\Stock\Valuation;

/*
 * UT-MONEY-01 (costing): the BR-15 and BR-17 worked examples of docs/01 §6.6, step by step, as
 * pure integer arithmetic. Quantities are thousandths, values whole rupiah.
 */

describe('UT-MONEY-01 (BR-15 moving average)', function () {
    it('follows the worked example from receiving to selling the whole balance', function () {
        [$qty, $value] = [10_000, 20_000];

        [$add] = Valuation::receiving($qty, $value, 20_000, 10_000, 5_000, 5_000, 2_600);
        [$qty, $value] = [$qty + 5_000, $value + $add];
        expect([$qty, $value])->toBe([15_000, 33_000]);

        [$cost, $missing] = Valuation::removal($qty, $value, 13_000, 5_000, 4_000);
        expect([$cost, $missing])->toBe([8_800, false]);
        [$qty, $value] = [$qty - 4_000, $value - $cost];
        expect([$qty, $value])->toBe([11_000, 24_200]);

        // Restocked return of one sold at the 8.800 / 4 snapshot.
        [$qty, $value] = [$qty + 1_000, $value + 2_200];
        expect(Valuation::removal($qty, $value, 13_000, 5_000, 12_000))->toBe([26_400, false]);
    });

    it('rounds non-divisible removals half up', function () {
        expect(Valuation::removal(3_000, 10_000, null, null, 1_000))->toBe([3_333, false])
            ->and(Valuation::removal(3_000, 10_000, null, null, 2_000))->toBe([6_667, false]);
    });

    it('uses the last purchase cost at or below zero and recovers on receiving', function () {
        [$cost, $missing] = Valuation::removal(0, 0, 13_000, 5_000, 2_000);
        expect([$cost, $missing])->toBe([5_200, false]);

        [$add] = Valuation::receiving(-2_000, -5_200, 13_000, 5_000, 10_000, 10_000, 2_500);
        expect([-2_000 + 10_000, -5_200 + $add])->toBe([8_000, 19_800]);
    });

    it('takes the whole value plus the last cost for a removal larger than the balance', function () {
        expect(Valuation::removal(1_000, 2_100, 13_000, 5_000, 3_000))->toBe([2_100 + 5_200, false])
            ->and(Valuation::removal(1_000, 2_100, null, null, 3_000))->toBe([2_100, true]);
    });

    it('flags missing cost instead of estimating it', function () {
        expect(Valuation::removal(0, 0, null, null, 1_000))->toBe([0, true])
            ->and(Valuation::receiving(0, 0, null, null, 1_000, 1_000, null))->toBe([0, true]);
    });

    it('values a pack receiving by the entered packs and a costless line at the average', function () {
        // 2 Dus x 48.000, Dus = 24 pcs.
        expect(Valuation::receiving(0, 0, null, null, 2_000, 48_000, 48_000))->toBe([96_000, false]);
        // BR-17: no cost entered, 15 pcs worth 33.000 → 5 more at the average 2.200.
        expect(Valuation::receiving(15_000, 33_000, 13_000, 5_000, 5_000, 5_000, null))->toBe([11_000, false])
            ->and(Valuation::receiving(0, 0, 13_000, 5_000, 5_000, 5_000, null))->toBe([13_000, false]);
    });
    it('flags a removal from stock that only counts brought in, with no purchase cost ever', function () {
        // An opening count of a quick registration: 5 pcs worth Rp0 and no last cost.
        expect(Valuation::removal(5_000, 0, null, null, 1_000))->toBe([0, true])
            ->and(Valuation::removal(5_000, 0, null, null, 5_000))->toBe([0, true])
            // Received free of charge is a known cost of Rp0, not a missing one.
            ->and(Valuation::removal(5_000, 0, 0, 5_000, 1_000))->toBe([0, false]);
    });

    it('never returns a negative cost when a positive balance carries a negative value', function () {
        // KASIR-DEF-005: sold 2 into negative stock at a last cost of 3.333, then 3 received at 1.000:
        // 1 pcs worth -3.666. Any removal takes the last cost (or 0) and is flagged.
        expect(Valuation::removal(1_000, -3_666, 3_000, 3_000, 1_000))->toBe([1_000, true])
            ->and(Valuation::removal(4_000, -3_666, 3_000, 3_000, 1_000))->toBe([1_000, true])
            ->and(Valuation::removal(1_000, -3_666, 3_000, 3_000, 2_000))->toBe([2_000, true])
            ->and(Valuation::removal(1_000, -3_666, null, null, 1_000))->toBe([0, true]);
        foreach ([[1, -1], [7_000, -50_000], [1_000, -1]] as [$qty, $value]) {
            foreach ([1, 500, 1_000, $qty, $qty + 1_000] as $remove) {
                expect(Valuation::removal($qty, $value, 13_000, 5_000, $remove)[0])->toBeGreaterThanOrEqual(0)
                    ->and(Valuation::removal($qty, $value, null, null, $remove)[0])->toBeGreaterThanOrEqual(0);
            }
        }
    });
    it('revalues an increase that lifts a balance from zero or below to the cost of what came in (KASIR-DEF-005 option A)', function () {
        // BR-15 negative example: -2 pcs worth -5.200, receive 10 at 2.500 → 8 pcs; worth 8 × 2.500 = 20.000, so +200.
        expect(StockLedger::revaluation(-2_000, 8_000, 19_800, 10_000, 25_000))->toBe(200)
            // 1 pcs worth -3.666 after 3 at 1.000: worth 1.000, so +4.666.
            ->and(StockLedger::revaluation(-2_000, 1_000, -3_666, 3_000, 3_000))->toBe(4_666)
            // Exactly to zero: worth 0.
            ->and(StockLedger::revaluation(-2_000, 0, -4_666, 2_000, 2_000))->toBe(4_666)
            // From zero with no value left: already the cost of what came in.
            ->and(StockLedger::revaluation(0, 5_000, 12_500, 5_000, 12_500))->toBe(0)
            // Non-divisible: 3 at 10.000 lifting -1 to 2 → mulDiv(10.000, 2, 3) = 6.667.
            ->and(StockLedger::revaluation(-1_000, 2_000, 6_000, 3_000, 10_000))->toBe(667);
        // No correction: a positive balance, an increase still below zero, a decrease.
        expect(StockLedger::revaluation(1_000, 4_000, 10_000, 3_000, 9_000))->toBe(0)
            ->and(StockLedger::revaluation(-5_000, -2_000, -6_000, 3_000, 3_000))->toBe(0)
            ->and(StockLedger::revaluation(-1_000, -3_000, -9_000, -2_000, -6_000))->toBe(0);
    });
});
