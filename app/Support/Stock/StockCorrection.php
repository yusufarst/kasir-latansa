<?php

namespace App\Support\Stock;

use App\Models\Outlet;
use App\Models\User;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Numbering;
use App\Support\Qty;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One-line stock correction from a flagged Kasir line, commit C-10 (docs/03 §5, BR-16, POS-LINE-CORRECT):
 * a one-line SO document is created and posted in a single transaction, so a count and its posting never
 * exist apart. Locks follow the global order: the product shared (b2), its balance FOR UPDATE (c), then the
 * SO number (e). The system quantity of the line is the balance read under that lock, so the delta applied
 * is `counted − balance` and the balance ends exactly at the counted quantity (INV-01, INV-11: counted ≥ 0).
 * The route needs stock.count and stock.count_post; there is no approval for this action.
 */
final class StockCorrection
{
    public const ACTION = 'stock.corrections.store';

    /** @param  array{client_uuid: string, product_id: int, counted_qty_milli: int}  $input */
    public static function commit(User $user, Outlet $outlet, array $input): CommitResult
    {
        $payload = ['outlet_id' => $outlet->id, 'product_id' => (int) $input['product_id'], 'counted_qty_milli' => (int) $input['counted_qty_milli']];

        return Commit::run($user, self::ACTION, $input['client_uuid'], $payload, function () use ($user, $outlet, $payload): CommitResult {
            Numbering::assertOpen();

            // (b2) the product, shared: its tracking cannot change until this commit ends.
            $product = DB::selectOne(
                'SELECT p.id, p.name, p.code, p.track_stock, u.code AS unit_code, u.allows_decimal
                 FROM products p JOIN units u ON u.id = p.unit_id WHERE p.id = ? FOR SHARE OF p',
                [$payload['product_id']],
            );
            if ($product === null) {
                throw ValidationException::withMessages(['product_id' => 'Produk tidak ditemukan.']);
            }
            if (! $product->track_stock) {
                throw ValidationException::withMessages(['product_id' => 'Stok produk ini tidak dicatat.']);
            }
            $counted = $payload['counted_qty_milli'];
            if ($counted < 0 || $counted > StockCount::MAX_QTY_MILLI || (! $product->allows_decimal && ! Qty::isWhole($counted))) {
                throw ValidationException::withMessages(['counted_qty_milli' => 'Jumlah tidak valid.']);
            }

            // (c) the balance, then (e) the SO number.
            $balance = StockLedger::lock($outlet->id, [(int) $product->id])[(int) $product->id];
            $number = Numbering::next($outlet->id, $outlet->code, 'SO', BusinessTime::date());
            $posted = CountPosting::post($outlet->id, $number, 'correction', $user->id, (int) $product->id, $balance, $counted);

            Audit::record('stock_count.posted', null, [
                'number' => $number, 'lines' => 1, 'adjusted' => $posted['delta_qty_milli'] !== 0 ? 1 : 0, 'source' => 'correction',
                'product' => $product->code, 'system_qty_milli' => $posted['system_qty_milli'], 'counted_qty_milli' => $counted,
            ], $number, $outlet->id, $user);

            return new CommitResult([
                'document_id' => $posted['document_id'],
                'number' => $number,
                'product_id' => (int) $product->id,
                'produk' => $product->name,
                'unit' => $product->unit_code,
                'system_qty_milli' => $posted['system_qty_milli'],
                'counted_qty_milli' => $counted,
                'delta_qty_milli' => $posted['delta_qty_milli'],
            ], 'stock_document', $posted['document_id']);
        }, $outlet->id);
    }
}
