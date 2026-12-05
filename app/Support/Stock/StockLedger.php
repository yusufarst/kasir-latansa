<?php

namespace App\Support\Stock;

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
     * @param  object{qty_milli: int, value: int}  $balance  the locked balance, updated in place
     * @param  array{type: string, source_type: string, source_id: int, document_number: string, user_id: int, business_date: string}  $source
     */
    public static function move(int $outletId, int $productId, object $balance, int $qtyDelta, int $valueDelta, array $source): void
    {
        $balance->qty_milli += $qtyDelta;
        $balance->value += $valueDelta;

        DB::table('stock_movements')->insert([
            'outlet_id' => $outletId,
            'product_id' => $productId,
            'type' => $source['type'],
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
        DB::update(
            'UPDATE stock_balances SET qty_milli = ?, value = ?, updated_at = now() WHERE outlet_id = ? AND product_id = ?',
            [$balance->qty_milli, $balance->value, $outletId, $productId],
        );
    }
}
