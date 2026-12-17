<?php

namespace App\Support\Stock;

use App\Models\Outlet;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Approvals\Approvals;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Numbering;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Cancel a receipt, commit C-18 (KASIR-GAP-002, BR-18, docs/03 §5): a posted TB is reversed whole by a
 * BK `batal_penerimaan` that removes exactly its lines, quantities and values, so the balance goes back
 * to what it was before the receipt plus whatever came in since. It is refused once any of the received
 * stock has left (a sale, an issue, a count decrease after the receipt): the received value is then no
 * longer on the shelf, and a supplier return (BK `retur_pemasok`) is the way to send goods back.
 *
 * Locks: (a) the receipt FOR UPDATE (a second cancellation and supplier returns of it wait), (b2) its
 * products FOR SHARE, (c) their balances, (d) the Owner's approval token, (e) the BK number. The receipt
 * becomes CANCELLED; the last purchase cost of each product is taken again from the latest costed
 * receipt still posted.
 */
final class ReceiptCancel
{
    public const ACTION = 'stock.receive_cancel';

    /** @param  array{client_uuid: string, approval_token?: ?string}  $input */
    public static function run(User $user, Outlet $outlet, int $receiptId, array $input): CommitResult
    {
        $token = $input['approval_token'] ?? null;
        $needsToken = Approvals::required($user, self::ACTION, $token, $outlet);
        $payload = ['outlet_id' => $outlet->id, 'document_id' => $receiptId];

        return Commit::run($user, self::ACTION, $input['client_uuid'], $payload, function () use ($user, $outlet, $receiptId, $needsToken, $token): CommitResult {
            // (a) the receipt
            $receipt = DB::selectOne("SELECT id, number, status FROM stock_documents WHERE id = ? AND outlet_id = ? AND type = 'TB' FOR UPDATE", [$receiptId, $outlet->id]);
            if ($receipt === null) {
                throw new ApiError('NOT_FOUND');
            }
            if ($receipt->status !== 'POSTED') {
                throw new ApiError('DOCUMENT_STATE', ['status' => 'dibatalkan']);
            }
            $lines = DB::table('stock_document_lines')->where('stock_document_id', $receipt->id)->orderBy('line_no')->get();
            $received = self::perProduct($lines);
            $productIds = array_keys($received);

            // (b2) the products, shared in ascending id: tracking cannot change until commit
            $products = collect(DB::select(
                'SELECT id, name, track_stock FROM products WHERE id = ANY(?::bigint[]) ORDER BY id FOR SHARE',
                ['{'.implode(',', $productIds).'}'],
            ))->keyBy('id');
            // (c) the balances
            $balances = StockLedger::lock($outlet->id, $productIds);
            $blocked = self::blockedProduct($outlet->id, $receipt->id, $balances, $lines, $products);
            if ($blocked !== null) {
                throw new ApiError('RECEIPT_USED', ['produk' => $blocked]);
            }
            // (d) the approval token
            $approverId = $needsToken ? Approvals::consume($token, self::ACTION, ['document_id' => $receipt->id], $user, $outlet->id) : null;
            // (e) the number
            $businessDate = BusinessTime::date();
            $number = Numbering::next($outlet->id, $outlet->code, 'BK', $businessDate);

            $documentId = DB::table('stock_documents')->insertGetId([
                'outlet_id' => $outlet->id, 'type' => 'BK', 'number' => $number, 'business_date' => $businessDate,
                'status' => 'POSTED', 'source' => 'manual', 'reason' => 'batal_penerimaan', 'source_document_id' => $receipt->id,
                'created_by' => $user->id, 'posted_by' => $user->id, 'posted_at' => now(), 'approved_by' => $approverId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($lines as $line) {
                $lineId = DB::table('stock_document_lines')->insertGetId([
                    'stock_document_id' => $documentId, 'line_no' => $line->line_no, 'product_id' => $line->product_id,
                    'pack_id' => $line->pack_id, 'pack_name' => $line->pack_name, 'factor_milli' => $line->factor_milli,
                    'entered_qty_milli' => $line->entered_qty_milli, 'qty_milli' => $line->qty_milli,
                    'unit_cost' => $line->unit_cost, 'value' => $line->value, 'cost_missing' => $line->cost_missing,
                ]);
                StockLedger::move($outlet->id, (int) $line->product_id, $balances[(int) $line->product_id], -(int) $line->qty_milli, -(int) $line->value, [
                    'type' => 'ISSUE', 'source_type' => 'stock_document_line', 'source_id' => $lineId,
                    'document_number' => $number, 'user_id' => $user->id, 'business_date' => $businessDate,
                ]);
            }
            DB::table('stock_documents')->where('id', $receipt->id)->update(['status' => 'CANCELLED', 'cancelled_by' => $user->id, 'cancelled_at' => now(), 'updated_at' => now()]);
            foreach ($productIds as $productId) {
                self::restoreLastCost($outlet->id, $productId);
            }
            Audit::record('stock.receipt_cancelled', null, ['number' => $number, 'receipt' => $receipt->number, 'lines' => $lines->count()], $receipt->number, $outlet->id, $user, $approverId);

            return new CommitResult(['document_id' => $documentId, 'number' => $number, 'receipt' => $receipt->number], 'stock_document', $documentId);
        }, $outlet->id);
    }

    /**
     * First product name blocking cancellation of a posted receipt (outgoing movement, untracked stock, or
     * balance below the receipt's quantity/value), or null when cancellable (KASIR-GAP-002, KASIR-F17-303).
     *
     * @param  array<int, object>|null  $balances
     * @param  Collection<int, object>|null  $products
     */
    public static function blockedProduct(
        int $outletId,
        int $receiptId,
        ?array $balances = null,
        ?Collection $lines = null,
        ?Collection $products = null,
    ): ?string {
        $lines ??= DB::table('stock_document_lines')->where('stock_document_id', $receiptId)->orderBy('line_no')->get();
        $received = self::perProduct($lines);
        if ($received === []) {
            return null;
        }
        $productIds = array_keys($received);
        $products ??= collect(DB::select(
            'SELECT id, name, track_stock FROM products WHERE id = ANY(?::bigint[]) ORDER BY id',
            ['{'.implode(',', $productIds).'}'],
        ))->keyBy('id');
        $balances ??= DB::table('stock_balances')->where('outlet_id', $outletId)->whereIn('product_id', $productIds)->get()->keyBy('product_id')->all();

        foreach ($received as $productId => $r) {
            $balance = $balances[$productId] ?? null;
            $used = DB::table('stock_movements')->where('outlet_id', $outletId)->where('product_id', $productId)
                ->where('id', '>', $r['first_movement'])->where('qty_milli', '<', 0)->exists();
            if ($used || ! $products[$productId]->track_stock || ($balance?->qty_milli ?? 0) < $r['qty'] || ($balance?->value ?? 0) < $r['value']) {
                return (string) $products[$productId]->name;
            }
        }

        return null;
    }

    /**
     * The received quantity and value per product, and the first RECEIVE movement the receipt made for it.
     *
     * @return array<int, array{qty: int, value: int, first_movement: int}> keyed by ascending product id
     */
    private static function perProduct(Collection $lines): array
    {
        // The RECEIVE row of each line; a REVALUE row with the same source (KASIR-DEF-005 option A) is not stock that came in.
        $movements = DB::table('stock_movements')->where('source_type', 'stock_document_line')->where('type', 'RECEIVE')
            ->whereIn('source_id', $lines->pluck('id'))->pluck('id', 'source_id');
        $out = [];
        foreach ($lines as $line) {
            $id = (int) $line->product_id;
            $out[$id] ??= ['qty' => 0, 'value' => 0, 'first_movement' => PHP_INT_MAX];
            $out[$id]['qty'] += (int) $line->qty_milli;
            $out[$id]['value'] += (int) $line->value;
            $out[$id]['first_movement'] = min($out[$id]['first_movement'], (int) $movements[$line->id]);
        }
        ksort($out);

        return $out;
    }

    /** BR-15: the last purchase cost is that of the latest costed line of a receipt still posted, or none. */
    private static function restoreLastCost(int $outletId, int $productId): void
    {
        $last = DB::table('stock_document_lines as l')->join('stock_documents as d', 'd.id', '=', 'l.stock_document_id')
            ->where('d.outlet_id', $outletId)->where('d.type', 'TB')->where('d.status', 'POSTED')
            ->where('l.product_id', $productId)->whereNotNull('l.unit_cost')
            ->orderByDesc('l.id')->first(['l.value', 'l.qty_milli']);
        DB::update('UPDATE stock_balances SET last_cost_value = ?, last_cost_qty_milli = ? WHERE outlet_id = ? AND product_id = ?',
            [$last?->value, $last?->qty_milli, $outletId, $productId]);
    }
}
