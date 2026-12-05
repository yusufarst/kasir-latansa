<?php

namespace App\Support\Stock;

use App\Models\Outlet;
use App\Models\User;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Money;
use App\Support\Numbering;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Posting a receiving document (TB, commit C-04 work, BR-15, BR-17) inside the caller's transaction:
 * balances locked in ascending product_id (step c), then the TB number (step e), then the posted
 * document, its lines, RECEIVE movements, balances and last purchase cost. VS3 uses it for opening
 * stock; VS4 wraps it in the idempotent commit behind the receiving screen.
 */
final class Receiving
{
    /**
     * @param  list<array{product_id: int, entered_qty_milli: int, unit_cost: ?int, pack_id?: ?int}>  $lines
     * @param  array{supplier_name?: ?string, reference_no?: ?string, note?: ?string, source?: string}  $header
     */
    public static function post(User $user, Outlet $outlet, array $lines, array $header = []): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Receiving::post runs inside the commit transaction.');
        }
        $businessDate = BusinessTime::date();
        $packs = DB::table('product_packs')->whereIn('id', array_filter(array_column($lines, 'pack_id')))->get()->keyBy('id');

        $balances = StockLedger::lock($outlet->id, array_column($lines, 'product_id'));
        $number = Numbering::next($outlet->id, $outlet->code, 'TB', $businessDate);

        $documentId = DB::table('stock_documents')->insertGetId([
            'outlet_id' => $outlet->id, 'type' => 'TB', 'number' => $number, 'business_date' => $businessDate,
            'status' => 'POSTED', 'source' => $header['source'] ?? 'manual',
            'supplier_name' => $header['supplier_name'] ?? null, 'reference_no' => $header['reference_no'] ?? null, 'note' => $header['note'] ?? null,
            'created_by' => $user->id, 'posted_by' => $user->id, 'posted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ($lines as $i => $line) {
            $pack = isset($line['pack_id']) ? $packs[$line['pack_id']] ?? null : null;
            if (isset($line['pack_id']) && ($pack === null || (int) $pack->product_id !== (int) $line['product_id'])) {
                throw new LogicException('Pack does not belong to the product.');
            }
            $factor = $pack ? (int) $pack->factor_milli : 1000;
            $qty = Money::mulDiv($line['entered_qty_milli'], $factor, 1000);
            $balance = $balances[$line['product_id']];
            [$value, $missing] = Valuation::receiving($balance->qty_milli, $balance->value, $balance->last_cost_value, $balance->last_cost_qty_milli, $line['entered_qty_milli'], $qty, $line['unit_cost']);

            $lineId = DB::table('stock_document_lines')->insertGetId([
                'stock_document_id' => $documentId, 'line_no' => $i + 1, 'product_id' => $line['product_id'],
                'pack_id' => $pack?->id, 'pack_name' => $pack?->name, 'factor_milli' => $factor,
                'entered_qty_milli' => $line['entered_qty_milli'], 'qty_milli' => $qty,
                'unit_cost' => $line['unit_cost'], 'value' => $value, 'cost_missing' => $missing,
            ]);
            StockLedger::move($outlet->id, $line['product_id'], $balance, $qty, $value, [
                'type' => 'RECEIVE', 'source_type' => 'stock_document_line', 'source_id' => $lineId,
                'document_number' => $number, 'user_id' => $user->id, 'business_date' => $businessDate,
            ]);
            // A costed line sets the last purchase cost (BR-15, BR-17); an uncosted one does not.
            if ($line['unit_cost'] !== null) {
                $balance->last_cost_value = $value;
                $balance->last_cost_qty_milli = $qty;
                DB::update('UPDATE stock_balances SET last_cost_value = ?, last_cost_qty_milli = ? WHERE outlet_id = ? AND product_id = ?', [$value, $qty, $outlet->id, $line['product_id']]);
            }
        }

        Audit::record('stock.received', null, ['number' => $number, 'lines' => count($lines)], $number, $outlet->id, $user);

        return $documentId;
    }
}
