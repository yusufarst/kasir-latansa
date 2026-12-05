<?php

namespace App\Support\Stock;

use App\Models\Outlet;
use App\Models\User;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Money;
use App\Support\Numbering;
use App\Support\Permissions;
use App\Support\Qty;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Receiving, commit C-04 (docs/03 §5, BR-15, BR-17): one transaction that claims the key, locks the
 * received products (shared, ascending id), their balances (ascending product_id) and then the TB
 * number, re-checks every line against the locked state and writes the posted document, its lines,
 * the RECEIVE movements, the balances and the last purchase cost, or nothing at all.
 *
 * The client sends only product ids, packs, entered quantities, costs per entered unit and the
 * optional supplier, delivery-note number and note; quantities in the base unit, values, the number,
 * the outlet, the user and the time come from the server.
 */
final class Receiving
{
    public const ACTION = 'stock.receive.store';

    public const MAX_QTY_MILLI = 99_999_000;

    /**
     * @param  array{client_uuid: string, lines: list<array{product_id: int, entered_qty_milli: int, unit_cost?: ?int, pack_id?: ?int}>, supplier_name?: ?string, reference_no?: ?string, note?: ?string}  $input
     */
    public static function commit(User $user, Outlet $outlet, array $input): CommitResult
    {
        $lines = array_map(fn (array $l) => [
            'product_id' => (int) $l['product_id'],
            'pack_id' => isset($l['pack_id']) ? (int) $l['pack_id'] : null,
            'entered_qty_milli' => (int) $l['entered_qty_milli'],
            'unit_cost' => isset($l['unit_cost']) ? (int) $l['unit_cost'] : null,
        ], array_values($input['lines']));
        $header = [
            'supplier_name' => self::clean($input['supplier_name'] ?? null),
            'reference_no' => self::clean($input['reference_no'] ?? null),
            'note' => self::clean($input['note'] ?? null),
        ];

        // BR-17: with costing on every line carries its cost per entered unit.
        if (Permissions::flagOn('KASIR_COSTING')) {
            $missing = [];
            foreach ($lines as $i => $line) {
                if ($line['unit_cost'] === null) {
                    $missing["lines.$i.unit_cost"] = 'Harga beli wajib diisi.';
                }
            }
            if ($missing !== []) {
                throw ValidationException::withMessages($missing);
            }
        }

        $payload = ['outlet_id' => $outlet->id, 'lines' => $lines] + $header;

        return Commit::run($user, self::ACTION, $input['client_uuid'], $payload, function () use ($user, $outlet, $lines, $header): CommitResult {
            $documentId = self::post($user, $outlet, $lines, $header);

            return new CommitResult(self::response($documentId), 'stock_document', $documentId);
        }, $outlet->id);
    }

    /** @return array{document_id: int, number: string, products: int} */
    public static function response(int $documentId): array
    {
        return [
            'document_id' => $documentId,
            'number' => (string) DB::table('stock_documents')->where('id', $documentId)->value('number'),
            'products' => DB::table('stock_document_lines')->where('stock_document_id', $documentId)->distinct()->count('product_id'),
        ];
    }

    /**
     * Posts a receiving document inside the caller's transaction (the commit above, opening stock in
     * the seeder): locks, checks, number, document, lines, movements, last cost and audit.
     *
     * @param  list<array{product_id: int, entered_qty_milli: int, unit_cost: ?int, pack_id?: ?int}>  $lines
     * @param  array{supplier_name?: ?string, reference_no?: ?string, note?: ?string, source?: string}  $header
     */
    public static function post(User $user, Outlet $outlet, array $lines, array $header = []): int
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Receiving::post runs inside the commit transaction.');
        }
        $businessDate = BusinessTime::date();
        $productIds = array_values(array_unique(array_map(fn ($l) => (int) $l['product_id'], $lines)));
        sort($productIds);

        // (b2) the products, shared in ascending id: active and tracked hold until commit.
        $products = collect(DB::select(
            'SELECT p.id, p.is_active, p.track_stock, u.allows_decimal FROM products p JOIN units u ON u.id = p.unit_id
             WHERE p.id = ANY(?::bigint[]) ORDER BY p.id FOR SHARE OF p',
            ['{'.implode(',', $productIds).'}'],
        ))->keyBy('id');
        $packs = DB::table('product_packs')->whereIn('id', array_filter(array_column($lines, 'pack_id')))->get()->keyBy('id');

        $resolved = [];
        $errors = [];
        foreach ($lines as $i => $line) {
            $product = $products[$line['product_id']] ?? null;
            $packId = $line['pack_id'] ?? null;
            $pack = $packId !== null ? $packs[$packId] ?? null : null;
            if ($product === null || ! $product->is_active) {
                $errors["lines.$i.product_id"] = 'Produk tidak ditemukan atau tidak aktif.';

                continue;
            }
            if (! $product->track_stock) {
                $errors["lines.$i.product_id"] = 'Stok produk ini tidak dicatat.';

                continue;
            }
            if ($packId !== null && ($pack === null || (int) $pack->product_id !== (int) $product->id || ! $pack->is_active)) {
                $errors["lines.$i.pack_id"] = 'Kemasan tidak valid.';

                continue;
            }
            // Packs are counted whole; the base unit is whole unless it allows decimals.
            if (($pack !== null || ! $product->allows_decimal) && ! Qty::isWhole($line['entered_qty_milli'])) {
                $errors["lines.$i.entered_qty_milli"] = 'Jumlah tidak valid.';

                continue;
            }
            $factor = $pack !== null ? (int) $pack->factor_milli : 1000;
            $qty = Money::mulDiv($line['entered_qty_milli'], $factor, 1000);
            if ($qty <= 0 || $qty > self::MAX_QTY_MILLI) {
                $errors["lines.$i.entered_qty_milli"] = 'Jumlah tidak valid.';

                continue;
            }
            $resolved[] = $line + ['pack' => $pack, 'factor' => $factor, 'qty' => $qty];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        // (c) balances in ascending product_id, then (e) the number.
        $balances = StockLedger::lock($outlet->id, $productIds);
        $number = Numbering::next($outlet->id, $outlet->code, 'TB', $businessDate);

        $documentId = DB::table('stock_documents')->insertGetId([
            'outlet_id' => $outlet->id, 'type' => 'TB', 'number' => $number, 'business_date' => $businessDate,
            'status' => 'POSTED', 'source' => $header['source'] ?? 'manual',
            'supplier_name' => $header['supplier_name'] ?? null, 'reference_no' => $header['reference_no'] ?? null, 'note' => $header['note'] ?? null,
            'created_by' => $user->id, 'posted_by' => $user->id, 'posted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ($resolved as $i => $line) {
            $balance = $balances[$line['product_id']];
            [$value, $missing] = Valuation::receiving($balance->qty_milli, $balance->value, $balance->last_cost_value, $balance->last_cost_qty_milli, $line['entered_qty_milli'], $line['qty'], $line['unit_cost']);

            $lineId = DB::table('stock_document_lines')->insertGetId([
                'stock_document_id' => $documentId, 'line_no' => $i + 1, 'product_id' => $line['product_id'],
                'pack_id' => $line['pack']?->id, 'pack_name' => $line['pack']?->name, 'factor_milli' => $line['factor'],
                'entered_qty_milli' => $line['entered_qty_milli'], 'qty_milli' => $line['qty'],
                'unit_cost' => $line['unit_cost'], 'value' => $value, 'cost_missing' => $missing,
            ]);
            StockLedger::move($outlet->id, $line['product_id'], $balance, $line['qty'], $value, [
                'type' => 'RECEIVE', 'source_type' => 'stock_document_line', 'source_id' => $lineId,
                'document_number' => $number, 'user_id' => $user->id, 'business_date' => $businessDate,
            ]);
            // A costed line sets the last purchase cost (BR-15, BR-17); an uncosted one does not.
            if ($line['unit_cost'] !== null) {
                $balance->last_cost_value = $value;
                $balance->last_cost_qty_milli = $line['qty'];
                DB::update('UPDATE stock_balances SET last_cost_value = ?, last_cost_qty_milli = ? WHERE outlet_id = ? AND product_id = ?', [$value, $line['qty'], $outlet->id, $line['product_id']]);
            }
        }

        Audit::record('stock.received', null, ['number' => $number, 'lines' => count($resolved)], $number, $outlet->id, $user);

        return $documentId;
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }
}
