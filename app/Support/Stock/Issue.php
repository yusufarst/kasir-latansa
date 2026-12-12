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

    public const REASONS = ['dipakai', 'rusak', 'kedaluwarsa', 'hilang', 'sampel', 'retur_pemasok', 'lainnya'];

    /** KASIR-GAP-002: goods sent back to the supplier of a posted receipt, valued at that receipt's cost. */
    public const SUPPLIER_RETURN = 'retur_pemasok';

    /**
     * @param  array{client_uuid: string, reason: string, note?: ?string, receipt_number?: ?string, lines: list<array{product_id: int, entered_qty_milli: int, pack_id?: ?int}>}  $input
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
        $receiptNumber = $input['reason'] === self::SUPPLIER_RETURN ? self::clean($input['receipt_number'] ?? null) : null;
        if ($input['reason'] === self::SUPPLIER_RETURN && $receiptNumber === null) {
            throw ValidationException::withMessages(['receipt_number' => 'Isi nomor penerimaan barang yang diretur.']);
        }
        $payload = ['outlet_id' => $outlet->id, 'reason' => $input['reason'], 'note' => $note, 'receipt_number' => $receiptNumber, 'lines' => $lines];

        return Commit::run($user, self::ACTION, $input['client_uuid'], $payload, function () use ($user, $outlet, $lines, $payload): CommitResult {
            $documentId = self::post($user, $outlet, $lines, $payload['reason'], $payload['note'], $payload['receipt_number']);

            return new CommitResult(Receiving::response($documentId), 'stock_document', $documentId);
        }, $outlet->id);
    }

    /** @param  list<array{product_id: int, entered_qty_milli: int, pack_id: ?int}>  $lines */
    private static function post(User $user, Outlet $outlet, array $lines, string $reason, ?string $note, ?string $receiptNumber): int
    {
        $businessDate = BusinessTime::date();
        $productIds = array_values(array_unique(array_column($lines, 'product_id')));
        sort($productIds);
        // (a) a supplier return locks the receipt it returns goods of: its other returns and its cancellation wait.
        $receipt = $receiptNumber === null ? null : self::receipt($outlet, $receiptNumber);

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
            if ($receipt !== null && ! isset($receipt['products'][$line['product_id']])) {
                $errors["lines.$i.product_id"] = "Produk ini tidak ada di penerimaan {$receipt['number']}.";

                continue;
            }
            $resolved[] = $line + ['product' => $product, 'pack' => $pack, 'factor' => $factor, 'qty' => $qty];
        }
        if ($errors === [] && $receipt !== null) {
            // At most what the receipt brought in, less what earlier returns of it already sent back.
            $asked = [];
            foreach ($resolved as $line) {
                $asked[$line['product_id']] = ($asked[$line['product_id']] ?? 0) + $line['qty'];
            }
            foreach ($resolved as $i => $line) {
                $left = $receipt['products'][$line['product_id']]['left'];
                if ($asked[$line['product_id']] > $left) {
                    $errors["lines.$i.entered_qty_milli"] = $left > 0
                        ? 'Paling banyak '.Qty::format($left).' '.$line['product']->unit_code." bisa diretur dari {$receipt['number']}."
                        : "Barang ini dari {$receipt['number']} sudah diretur semua.";
                }
            }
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
            'status' => 'POSTED', 'source' => 'manual', 'reason' => $reason, 'note' => $note, 'source_document_id' => $receipt['id'] ?? null,
            'created_by' => $user->id, 'posted_by' => $user->id, 'posted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($resolved as $i => $line) {
            $balance = $balances[$line['product_id']];
            // BR-15: the removed value follows the balance as it moves line by line; a supplier return takes the
            // cost the goods came in at (KASIR-GAP-002), within what the balance holds.
            [$value, $missing] = $receipt !== null
                ? self::returnValue($balance, $receipt['products'][$line['product_id']], $line['qty'])
                : Valuation::removal($balance->qty_milli, $balance->value, $balance->last_cost_value, $balance->last_cost_qty_milli, $line['qty']);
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
        Audit::record('stock.issued', null, ['number' => $number, 'reason' => $reason, 'lines' => count($resolved)] + ($receipt !== null ? ['receipt' => $receipt['number']] : []), $number, $outlet->id, $user);

        return $documentId;
    }

    /**
     * The posted receipt a supplier return refers to, locked, with per product what it received (quantity and
     * value) and what is left to return after earlier returns of it.
     *
     * @return array{id: int, number: string, products: array<int, array{qty: int, value: int, left: int, cost_missing: bool}>}
     */
    private static function receipt(Outlet $outlet, string $number): array
    {
        $receipt = DB::selectOne("SELECT id, number, status FROM stock_documents WHERE outlet_id = ? AND type = 'TB' AND upper(number) = upper(?) FOR UPDATE", [$outlet->id, $number]);
        if ($receipt === null) {
            throw ValidationException::withMessages(['receipt_number' => 'Nomor penerimaan tidak ditemukan di outlet ini.']);
        }
        if ($receipt->status !== 'POSTED') {
            throw ValidationException::withMessages(['receipt_number' => "Penerimaan {$receipt->number} sudah dibatalkan."]);
        }
        $returned = DB::table('stock_document_lines as l')->join('stock_documents as d', 'd.id', '=', 'l.stock_document_id')
            ->where('d.source_document_id', $receipt->id)->where('d.reason', self::SUPPLIER_RETURN)->where('d.status', 'POSTED')
            ->groupBy('l.product_id')->selectRaw('l.product_id, sum(l.qty_milli) AS qty')->pluck('qty', 'product_id');
        $products = [];
        foreach (DB::table('stock_document_lines')->where('stock_document_id', $receipt->id)->get() as $line) {
            $id = (int) $line->product_id;
            $products[$id] ??= ['qty' => 0, 'value' => 0, 'left' => 0, 'cost_missing' => false];
            $products[$id]['qty'] += (int) $line->qty_milli;
            $products[$id]['value'] += (int) $line->value;
            $products[$id]['cost_missing'] = $products[$id]['cost_missing'] || $line->cost_missing;
        }
        foreach ($products as $id => $p) {
            $products[$id]['left'] = $p['qty'] - (int) ($returned[$id] ?? 0);
        }

        return ['id' => (int) $receipt->id, 'number' => $receipt->number, 'products' => $products];
    }

    /**
     * The value a supplier return removes: the receipt's own cost for the quantity, but never more than a positive
     * balance holds, and all of it when the return empties the balance, so no value is left without stock and no
     * stock is left with a negative value (BR-15).
     *
     * @param  array{qty: int, value: int, cost_missing: bool}  $received
     * @return array{0: int, 1: bool}
     */
    private static function returnValue(object $balance, array $received, int $remove): array
    {
        $atCost = Money::mulDiv($received['value'], $remove, $received['qty']);
        if ($balance->qty_milli <= 0 || $balance->value < 0) {
            return [$atCost, $received['cost_missing']];
        }
        if ($remove >= $balance->qty_milli) {
            // The balance's whole value for what is there, the receipt's cost for any part beyond it.
            return [$balance->value + Money::mulDiv($received['value'], $remove - $balance->qty_milli, $received['qty']), $received['cost_missing']];
        }

        return [min($atCost, $balance->value), $received['cost_missing']];
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }
}
