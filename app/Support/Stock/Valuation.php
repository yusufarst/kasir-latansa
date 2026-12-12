<?php

namespace App\Support\Stock;

use App\Support\Money;

/**
 * Moving average by total value (BR-15, docs/03 §8), pure integer functions with no database access.
 * Quantities are thousandths, values whole rupiah.
 */
final class Valuation
{
    /**
     * The value removed when `$remove` leaves a balance of `$qty` and `$value` (sale, issue, count
     * decrease), and whether it had to be flagged as missing cost. Never negative.
     *
     * @return array{0: int, 1: bool} [value removed, cost missing]
     */
    public static function removal(int $qty, int $value, ?int $lastCostValue, ?int $lastCostQty, int $remove): array
    {
        $hasLast = $lastCostValue !== null && $lastCostQty !== null && $lastCostQty > 0;
        $atLast = fn (int $r): int => Money::mulDiv($lastCostValue, $r, $lastCostQty);

        if ($qty <= 0) {
            return $hasLast ? [$atLast($remove), false] : [0, true];
        }
        // KASIR-DEF-005: a positive balance can carry a negative value (sold into negative stock at the last cost,
        // then received cheaper). Its average is meaningless, so the removal takes the last purchase cost, or 0,
        // and is always flagged: a cost is never negative. The leftover value stays on the balance and is reported
        // by kasir:integrity (COST-01).
        if ($value < 0) {
            return [$hasLast ? $atLast($remove) : 0, true];
        }
        // Stock that arrived only through counts, with no purchase cost ever recorded, carries no
        // known cost: its zero value is flagged, so profit is not overstated (D-01, HOME-ATTN-COST).
        $unknown = ! $hasLast && $value === 0;
        if ($remove < $qty) {
            return [Money::mulDiv($value, $remove, $qty), $unknown];
        }
        if ($remove === $qty) {
            return [$value, $unknown];
        }

        // More than a positive balance: the whole value for what is there, the last cost for the rest.
        return $hasLast ? [$value + $atLast($remove - $qty), false] : [$value, true];
    }

    /**
     * The value a receiving line adds (BR-15, BR-17): its exact cost, or without a cost the current
     * average, else the last purchase cost, else 0 flagged as missing.
     *
     * @return array{0: int, 1: bool} [value added, cost missing]
     */
    public static function receiving(int $qty, int $value, ?int $lastCostValue, ?int $lastCostQty, int $enteredMilli, int $addMilli, ?int $unitCost): array
    {
        if ($unitCost !== null) {
            return [Money::mulDiv($enteredMilli, $unitCost, 1000), false];
        }
        if ($qty > 0 && $value > 0) {
            return [Money::mulDiv($value, $addMilli, $qty), false];
        }
        if ($lastCostValue !== null && $lastCostQty !== null && $lastCostQty > 0) {
            return [Money::mulDiv($lastCostValue, $addMilli, $lastCostQty), false];
        }

        return [0, true];
    }
}
