<?php

namespace App\Support\Stock;

use App\Support\BusinessTime;
use Illuminate\Support\Facades\DB;

/**
 * Posts one counted line as an SO document of its own (BR-16, BR-32): the one-line correction from a
 * Kasir line (C-10) and the opening count of a quick registration on the Kasir screen (C-16). Both run
 * inside their commit transaction with the product's balance already locked (step c of docs/03 §5) and
 * the SO number allocated last (step e). The value effect is StockCount::post's: a decrease removes
 * value by BR-15, an increase adds at the current average, else the last purchase cost, else 0.
 */
final class CountPosting
{
    /**
     * @param  object{qty_milli: int, value: int, last_cost_value: ?int, last_cost_qty_milli: ?int}  $balance  locked, updated in place
     * @param  'correction'|'quick_register'  $source
     * @return array{document_id: int, number: string, system_qty_milli: int, counted_qty_milli: int, delta_qty_milli: int, value_delta: int}
     */
    public static function post(int $outletId, string $number, string $source, int $userId, int $productId, object $balance, int $countedMilli): array
    {
        $system = $balance->qty_milli;
        $delta = $countedMilli - $system;
        $value = self::valueDelta($balance, $delta);
        $businessDate = BusinessTime::date();

        $documentId = DB::table('stock_documents')->insertGetId([
            'outlet_id' => $outletId, 'type' => 'SO', 'number' => $number, 'business_date' => $businessDate,
            'status' => 'POSTED', 'source' => $source, 'created_by' => $userId, 'posted_by' => $userId, 'posted_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $lineId = DB::table('stock_count_lines')->insertGetId([
            'stock_document_id' => $documentId, 'product_id' => $productId, 'counted_qty_milli' => $countedMilli, 'system_qty_milli' => $system,
            'counted_by' => $userId, 'counted_at' => now(), 'version' => 1, 'delta_qty_milli' => $delta, 'value_delta' => $value,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($delta !== 0) {
            StockLedger::move($outletId, $productId, $balance, $delta, $value, [
                'type' => 'COUNT', 'source_type' => 'stock_count_line', 'source_id' => $lineId,
                'document_number' => $number, 'user_id' => $userId, 'business_date' => $businessDate,
            ]);
        }

        return [
            'document_id' => $documentId, 'number' => $number, 'system_qty_milli' => $system,
            'counted_qty_milli' => $countedMilli, 'delta_qty_milli' => $delta, 'value_delta' => $value,
        ];
    }

    /** The value that moves with a count delta (BR-15, BR-16; docs/03 §8). */
    public static function valueDelta(object $balance, int $delta): int
    {
        if ($delta < 0) {
            return -Valuation::removal($balance->qty_milli, $balance->value, $balance->last_cost_value, $balance->last_cost_qty_milli, -$delta)[0];
        }
        if ($delta > 0) {
            return Valuation::receiving($balance->qty_milli, $balance->value, $balance->last_cost_value, $balance->last_cost_qty_milli, $delta, $delta, null)[0];
        }

        return 0;
    }
}
