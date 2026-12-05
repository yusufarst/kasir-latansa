<?php

namespace App\Support\Stock;

use App\Models\Outlet;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Money;
use App\Support\Numbering;
use App\Support\Qty;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Issue, commit C-05 (docs/03 §5, BR-14, BR-15, BR-18): one transaction that claims the key, locks the
 * issued products (shared, ascending id), their balances (ascending product_id) and the BK number,
 * re-checks the lines and the negative-stock rule against the locked balances and writes the posted
 * document, its lines with the removed value, the ISSUE movements and the audit entry.
 */
final class Issue
{
    public const ACTION = 'stock.issue.store';

    public const REASONS = ['dipakai', 'rusak', 'kedaluwarsa', 'hilang', 'sampel', 'lainnya'];

    /**
     * @param  array{client_uuid: string, reason: string, note?: ?string, lines: list<array{product_id: int, entered_qty_milli: int, pack_id?: ?int}>}  $input
     */
    public static function commit(User $user, Outlet $outlet, array $input): CommitResult
    {
        $note = self::clean($input['note'] ?? null);
        if ($input['reason'] === 'lainnya' && $note === null) {
            throw ValidationException::withMessages(['note' => 'Tulis alasan pengeluaran.']);
        }
        $lines = array_map(fn (array $l) => [
            'product_id' => (int) $l['product_id'],
            'pack_id' => isset($l['pack_id']) ? (int) $l['pack_id'] : null,
            'entered_qty_milli' => (int) $l['entered_qty_milli'],
        ], array_values($input['lines']));
        $payload = ['outlet_id' => $outlet->id, 'reason' => $input['reason'], 'note' => $note, 'lines' => $lines];

        return Commit::run($user, self::ACTION, $input['client_uuid'], $payload, function () use ($user, $outlet, $lines, $payload): CommitResult {
            $documentId = self::post($user, $outlet, $lines, $payload['reason'], $payload['note']);

            return new CommitResult(Receiving::response($documentId), 'stock_document', $documentId);
        }, $outlet->id);
    }

    /** @param  list<array{product_id: int, entered_qty_milli: int, pack_id: ?int}>  $lines */
    private static function post(User $user, Outlet $outlet, array $lines, string $reason, ?string $note): int
    {
        $businessDate = BusinessTime::date();
        $productIds = array_values(array_unique(array_column($lines, 'product_id')));
        sort($productIds);

        // (b2) the products, shared in ascending id: tracking cannot change until commit.
        $products = collect(DB::select(
            'SELECT p.id, p.name, p.track_stock, u.allows_decimal, u.code AS unit_code FROM products p JOIN units u ON u.id = p.unit_id
             WHERE p.id = ANY(?::bigint[]) ORDER BY p.id FOR SHARE OF p',
            ['{'.implode(',', $productIds).'}'],
        ))->keyBy('id');
        $packs = DB::table('product_packs')->whereIn('id', array_filter(array_column($lines, 'pack_id')))->get()->keyBy('id');

        $resolved = [];
        $errors = [];
        foreach ($lines as $i => $line) {
            $product = $products[$line['product_id']] ?? null;
            $pack = $line['pack_id'] !== null ? $packs[$line['pack_id']] ?? null : null;
            if ($product === null) {
                $errors["lines.$i.product_id"] = 'Produk tidak ditemukan.';

                continue;
            }
            if (! $product->track_stock) {
                $errors["lines.$i.product_id"] = 'Stok produk ini tidak dicatat.';

                continue;
            }
            if ($line['pack_id'] !== null && ($pack === null || (int) $pack->product_id !== (int) $product->id || ! $pack->is_active)) {
                $errors["lines.$i.pack_id"] = 'Kemasan tidak valid.';

                continue;
            }
            if (($pack !== null || ! $product->allows_decimal) && ! Qty::isWhole($line['entered_qty_milli'])) {
                $errors["lines.$i.entered_qty_milli"] = 'Jumlah tidak valid.';

                continue;
            }
            $factor = $pack !== null ? (int) $pack->factor_milli : 1000;
            $qty = Money::mulDiv($line['entered_qty_milli'], $factor, 1000);
            if ($qty <= 0 || $qty > Receiving::MAX_QTY_MILLI) {
                $errors["lines.$i.entered_qty_milli"] = 'Jumlah tidak valid.';

                continue;
            }
            $resolved[] = $line + ['product' => $product, 'pack' => $pack, 'factor' => $factor, 'qty' => $qty];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // (c) balances in ascending product_id; BR-14 on the per-product totals; then (e) the number.
        $balances = StockLedger::lock($outlet->id, $productIds);
        if (! DB::table('outlets')->where('id', $outlet->id)->value('allow_negative_stock')) {
            $totals = [];
            foreach ($resolved as $line) {
                $totals[$line['product_id']] = ($totals[$line['product_id']] ?? 0) + $line['qty'];
            }
            $short = [];
            foreach ($totals as $id => $qty) {
                if ($qty > $balances[$id]->qty_milli) {
                    $short[] = ['product_id' => $id, 'produk' => $products[$id]->name, 'available_milli' => max(0, $balances[$id]->qty_milli)];
                }
            }
            if ($short !== []) {
                throw new ApiError('INSUFFICIENT_STOCK', ['produk' => $short[0]['produk'], 'jumlah' => Qty::format($short[0]['available_milli']).' '.$products[$short[0]['product_id']]->unit_code], ['lines' => $short]);
            }
        }
        $number = Numbering::next($outlet->id, $outlet->code, 'BK', $businessDate);

        $documentId = DB::table('stock_documents')->insertGetId([
            'outlet_id' => $outlet->id, 'type' => 'BK', 'number' => $number, 'business_date' => $businessDate,
            'status' => 'POSTED', 'source' => 'manual', 'reason' => $reason, 'note' => $note,
            'created_by' => $user->id, 'posted_by' => $user->id, 'posted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($resolved as $i => $line) {
            $balance = $balances[$line['product_id']];
            // BR-15: the removed value follows the balance as it moves line by line.
            [$value, $missing] = Valuation::removal($balance->qty_milli, $balance->value, $balance->last_cost_value, $balance->last_cost_qty_milli, $line['qty']);
            $lineId = DB::table('stock_document_lines')->insertGetId([
                'stock_document_id' => $documentId, 'line_no' => $i + 1, 'product_id' => $line['product_id'],
                'pack_id' => $line['pack']?->id, 'pack_name' => $line['pack']?->name, 'factor_milli' => $line['factor'],
                'entered_qty_milli' => $line['entered_qty_milli'], 'qty_milli' => $line['qty'],
                'unit_cost' => null, 'value' => $value, 'cost_missing' => $missing,
            ]);
            StockLedger::move($outlet->id, $line['product_id'], $balance, -$line['qty'], -$value, [
                'type' => 'ISSUE', 'source_type' => 'stock_document_line', 'source_id' => $lineId,
                'document_number' => $number, 'user_id' => $user->id, 'business_date' => $businessDate,
            ]);
        }
        Audit::record('stock.issued', null, ['number' => $number, 'reason' => $reason, 'lines' => count($resolved)], $number, $outlet->id, $user);

        return $documentId;
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }
}
