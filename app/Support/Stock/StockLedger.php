<?php

namespace App\Support\Stock;

use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * The stock ledger (BR-13, INV-01): every change of a balance writes one immutable movement whose
 * `*_after` equals the new balance. Callers run inside the commit transaction and lock balances
 * through lock() first, in step (c) of the global order (docs/03 §5).
 */
final class StockLedger
{
    /**
     * Locks the balances of the products in ascending product_id, creating missing rows first so a
     * product's first movement never races another transaction's insert.
     *
     * @param  list<int>  $productIds
     * @return array<int, object{qty_milli: int, value: int, last_cost_value: ?int, last_cost_qty_milli: ?int}>
     */
    public static function lock(int $outletId, array $productIds): array
    {
        $ids = array_values(array_unique($productIds));
        sort($ids);
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '(?, ?)'));
        $bindings = [];
        foreach ($ids as $id) {
            array_push($bindings, $outletId, $id);
        }
        DB::insert("INSERT INTO stock_balances (outlet_id, product_id) VALUES $placeholders ON CONFLICT DO NOTHING", $bindings);

        $rows = DB::select(
            'SELECT product_id, qty_milli, value, last_cost_value, last_cost_qty_milli FROM stock_balances
             WHERE outlet_id = ? AND product_id = ANY(?::bigint[]) ORDER BY product_id FOR UPDATE',
            [$outletId, '{'.implode(',', $ids).'}'],
        );

        $balances = [];
        foreach ($rows as $row) {
            $balances[(int) $row->product_id] = (object) [
                'qty_milli' => (int) $row->qty_milli,
                'value' => (int) $row->value,
                'last_cost_value' => $row->last_cost_value === null ? null : (int) $row->last_cost_value,
                'last_cost_qty_milli' => $row->last_cost_qty_milli === null ? null : (int) $row->last_cost_qty_milli,
            ];
        }

        return $balances;
    }

    /**
     * Applies a locked movement: writes the ledger row and the new balance.
     *
     * KASIR-DEF-005 option A (BR-15): an increase that lifts a balance from zero or below to zero or above leaves it
     * valued at the cost of what came in, `mulDiv(value in, qty after, qty in)`. Stock sold below zero was costed at
     * the last purchase cost; whatever that left on the balance is cleared by a second row, REVALUE (quantity 0),
     * with the same source, so the correction is explicit, traceable and never negative stock value.
     *
     * @param  object{qty_milli: int, value: int}  $balance  the locked balance, updated in place
     * @param  array{type: string, source_type: string, source_id: int, document_number: string, user_id: int, business_date: string}  $source
     */
    public static function move(int $outletId, int $productId, object $balance, int $qtyDelta, int $valueDelta, array $source): void
    {
        $qtyBefore = $balance->qty_milli;
        $balance->qty_milli += $qtyDelta;
        $balance->value += $valueDelta;
        self::insert($outletId, $productId, $balance, $source['type'], $qtyDelta, $valueDelta, $source);

        $adjustment = self::revaluation($qtyBefore, $balance->qty_milli, $balance->value, $qtyDelta, $valueDelta);
        if ($adjustment !== 0) {
            $balance->value += $adjustment;
            self::insert($outletId, $productId, $balance, 'REVALUE', 0, $adjustment, $source);
        }

        DB::update(
            'UPDATE stock_balances SET qty_milli = ?, value = ?, updated_at = now() WHERE outlet_id = ? AND product_id = ?',
            [$balance->qty_milli, $balance->value, $outletId, $productId],
        );
    }

    /**
     * The value correction an increase needs (KASIR-DEF-005 option A): none unless it crosses from ≤ 0 to ≥ 0;
     * then the difference between the value the balance holds and the cost of what came in for the quantity left.
     */
    public static function revaluation(int $qtyBefore, int $qtyAfter, int $valueAfter, int $qtyDelta, int $valueDelta): int
    {
        if ($qtyDelta <= 0 || $qtyBefore > 0 || $qtyAfter < 0 || $valueDelta < 0) {
            return 0;
        }
        $target = $qtyAfter === 0 ? 0 : Money::mulDiv($valueDelta, $qtyAfter, $qtyDelta);

        return $target - $valueAfter;
    }

    /** @param  array{source_type: string, source_id: int, document_number: string, user_id: int, business_date: string}  $source */
    private static function insert(int $outletId, int $productId, object $balance, string $type, int $qtyDelta, int $valueDelta, array $source): void
    {
        DB::table('stock_movements')->insert([
            'outlet_id' => $outletId,
            'product_id' => $productId,
            'type' => $type,
            'qty_milli' => $qtyDelta,
            'value' => $valueDelta,
            'qty_after_milli' => $balance->qty_milli,
            'value_after' => $balance->value,
            'source_type' => $source['source_type'],
            'source_id' => $source['source_id'],
            'document_number' => $source['document_number'],
            'user_id' => $source['user_id'],
            'business_date' => $source['business_date'],
            'created_at' => now(),
        ]);
    }
}
