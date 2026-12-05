<?php

namespace App\Support\Sales;

use App\Models\Outlet;
use App\Models\Sale;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Money;
use App\Support\Numbering;
use App\Support\Qty;
use App\Support\Stock\StockLedger;
use App\Support\Stock\Valuation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Checkout, commit C-01 (docs/03 §5): one transaction that claims the key, locks the cashier's
 * shift, the sold products and their balances in the global order, re-checks every rule against
 * the locked state and writes the sale, its lines with price and cost snapshots, its payments, the
 * SALE movements, the balances, the number and the audit entry, or nothing at all.
 *
 * Nothing the client sends is trusted beyond product ids, quantities, the prices it showed (only
 * compared, RC-08), payment method ids, non-cash amounts, cash tendered and references: prices,
 * amounts, costs, totals, change, the cashier, the outlet, the shift, the number and the time all
 * come from the server.
 */
final class Checkout
{
    public const ACTION = 'pos.checkout';

    /**
     * @param  array{client_uuid: string, lines: list<array{product_id: int, qty_milli: int, expected_price: int}>, payments: list<array{payment_method_id: int, amount?: ?int, tendered?: ?int, reference?: ?string}>}  $input
     */
    public static function run(User $user, Outlet $outlet, array $input): CommitResult
    {
        [$lines, $payments] = [self::aggregate($input['lines']), self::normalisePayments($input['payments'])];
        $payload = ['outlet_id' => $outlet->id, 'lines' => $lines, 'payments' => $payments];

        return Commit::run($user, self::ACTION, $input['client_uuid'], $payload, fn () => self::commit($user, $outlet, $lines, $payments), $outlet->id);
    }

    /** The response of a recorded checkout, for the status endpoint and replays. */
    public static function response(Sale $sale): array
    {
        return [
            'sale_id' => $sale->id,
            'number' => $sale->number,
            'grand_total' => $sale->grand_total,
            'cash_tendered' => $sale->cash_tendered,
            'change_amount' => $sale->change_amount,
        ];
    }

    /**
     * @param  list<array{product_id: int, qty_milli: int, expected_price: int}>  $lines
     * @param  list<array{payment_method_id: int, amount: ?int, tendered: ?int, reference: ?string}>  $payments
     */
    private static function commit(User $user, Outlet $outlet, array $lines, array $payments): CommitResult
    {
        $businessDate = BusinessTime::date();
        $productIds = array_column($lines, 'product_id');

        // (b) the cashier's own shift, shared: a close waits for us, and we see a close that won.
        $shift = DB::selectOne(
            "SELECT id, status FROM shifts WHERE user_id = ? AND outlet_id = ? AND status IN ('OPEN', 'COUNTED') FOR SHARE",
            [$user->id, $outlet->id],
        );
        if ($shift === null) {
            throw new ApiError('SHIFT_NOT_OPEN');
        }
        if ($shift->status === 'COUNTED') {
            throw new ApiError('SHIFT_COUNTED');
        }

        // (b2) the sold products, shared in ascending id: price, sellability and tracking hold until commit.
        $sorted = $productIds;
        sort($sorted);
        $products = collect(DB::select(
            'SELECT p.id, p.code, p.name, p.price, p.is_active, p.is_sellable, p.track_stock, u.code AS unit_code, u.allows_decimal
             FROM products p JOIN units u ON u.id = p.unit_id
             WHERE p.id = ANY(?::bigint[]) ORDER BY p.id FOR SHARE OF p',
            ['{'.implode(',', $sorted).'}'],
        ))->keyBy('id');

        self::checkSellable($lines, $products);
        self::checkPrices($lines, $products);

        $priced = [];
        $subtotal = 0;
        foreach ($lines as $i => $line) {
            $product = $products[$line['product_id']];
            if (! $product->allows_decimal && ! Qty::isWhole($line['qty_milli'])) {
                throw ValidationException::withMessages(["lines.$i.qty_milli" => 'Jumlah tidak valid.']);
            }
            $amount = Money::lineAmount($line['qty_milli'], (int) $product->price);
            $subtotal += $amount;
            $priced[] = ['product' => $product, 'qty_milli' => $line['qty_milli'], 'unit_price' => (int) $product->price, 'line_amount' => $amount];
        }
        $grandTotal = $subtotal; // discounts arrive with VS12 (CAP-22)
        if ($grandTotal <= 0) {
            throw ValidationException::withMessages(['lines' => 'Total belanja harus lebih dari Rp0.']);
        }

        [$applied, $tendered, $change] = self::settle($grandTotal, $payments);

        // (c) balances of the tracked products, in ascending product_id.
        $tracked = array_values(array_filter($productIds, fn ($id) => (bool) $products[$id]->track_stock));
        $balances = StockLedger::lock($outlet->id, $tracked);
        $allowNegative = (bool) DB::table('outlets')->where('id', $outlet->id)->value('allow_negative_stock');
        if (! $allowNegative) {
            self::checkStock($priced, $balances);
        }

        // (e) the number, last.
        $number = Numbering::next($outlet->id, $outlet->code, 'SALE', $businessDate);

        $sale = Sale::query()->create([
            'outlet_id' => $outlet->id,
            'shift_id' => $shift->id,
            'user_id' => $user->id,
            'number' => $number,
            'business_date' => $businessDate,
            'status' => 'COMPLETED',
            'subtotal' => $subtotal,
            'discount_amount' => 0,
            'grand_total' => $grandTotal,
            'cash_tendered' => $tendered,
            'change_amount' => $change,
        ]);

        $costTotal = 0;
        $costMissing = false;
        foreach ($priced as $i => $line) {
            $product = $line['product'];
            [$cost, $missing] = [0, false];
            $balance = $balances[$product->id] ?? null;
            if ($balance !== null) {
                [$cost, $missing] = Valuation::removal($balance->qty_milli, $balance->value, $balance->last_cost_value, $balance->last_cost_qty_milli, $line['qty_milli']);
            }
            $lineId = DB::table('sale_lines')->insertGetId([
                'sale_id' => $sale->id,
                'line_no' => $i + 1,
                'product_id' => $product->id,
                'product_code' => $product->code,
                'product_name' => $product->name,
                'unit_code' => $product->unit_code,
                'track_stock' => (bool) $product->track_stock,
                'qty_milli' => $line['qty_milli'],
                'unit_price' => $line['unit_price'],
                'line_amount' => $line['line_amount'],
                'discount_amount' => 0,
                'net_amount' => $line['line_amount'],
                'cost_amount' => $cost,
                'cost_missing' => $missing,
            ]);
            if ($balance !== null) {
                StockLedger::move($outlet->id, $product->id, $balance, -$line['qty_milli'], -$cost, [
                    'type' => 'SALE', 'source_type' => 'sale_line', 'source_id' => $lineId,
                    'document_number' => $number, 'user_id' => $user->id, 'business_date' => $businessDate,
                ]);
            }
            $costTotal += $cost;
            $costMissing = $costMissing || $missing;
        }

        foreach ($applied as $payment) {
            DB::table('sale_payments')->insert(['sale_id' => $sale->id] + $payment);
        }

        Audit::record('sale.completed', $sale, [
            'grand_total' => $grandTotal,
            'lines' => count($priced),
            'payments' => array_map(fn ($p) => ['method' => $p['method_name'], 'amount' => $p['amount']], $applied),
        ], $number, $outlet->id, $user);

        return new CommitResult(self::response($sale), 'sale', $sale->id);
    }

    /**
     * One line per product (the cart merges them): repeated lines add up before any stock check, so
     * a product is priced, locked and checked once. The first line's position and price are kept;
     * differing prices for one product are a malformed request.
     *
     * @param  list<array{product_id: int|string, qty_milli: int|string, expected_price: int|string}>  $lines
     * @return list<array{product_id: int, qty_milli: int, expected_price: int}>
     */
    private static function aggregate(array $lines): array
    {
        $merged = [];
        foreach ($lines as $i => $line) {
            $id = (int) $line['product_id'];
            $price = (int) $line['expected_price'];
            if (isset($merged[$id]) && $merged[$id]['expected_price'] !== $price) {
                throw ValidationException::withMessages(["lines.$i.expected_price" => 'Harga barang yang sama harus sama.']);
            }
            $merged[$id] ??= ['product_id' => $id, 'qty_milli' => 0, 'expected_price' => $price];
            $merged[$id]['qty_milli'] += (int) $line['qty_milli'];
            if ($merged[$id]['qty_milli'] > 99_999_000) {
                throw ValidationException::withMessages(["lines.$i.qty_milli" => 'Jumlah tidak valid.']);
            }
        }

        return array_values($merged);
    }

    /** @return list<array{payment_method_id: int, amount: ?int, tendered: ?int, reference: ?string}> */
    private static function normalisePayments(array $payments): array
    {
        return array_values(array_map(fn (array $p) => [
            'payment_method_id' => (int) $p['payment_method_id'],
            'amount' => isset($p['amount']) ? (int) $p['amount'] : null,
            'tendered' => isset($p['tendered']) ? (int) $p['tendered'] : null,
            'reference' => isset($p['reference']) && trim((string) $p['reference']) !== '' ? trim((string) $p['reference']) : null,
        ], $payments));
    }

    /** BR-20: every line's product exists, is active, sellable and priced; all failures are listed. */
    private static function checkSellable(array $lines, $products): void
    {
        $failures = [];
        foreach ($lines as $line) {
            $p = $products[$line['product_id']] ?? null;
            $reason = match (true) {
                $p === null => 'tidak ditemukan',
                ! $p->is_active => 'nonaktif',
                ! $p->is_sellable => 'tidak untuk dijual',
                (int) $p->price <= 0 => 'belum ada harga',
                default => null,
            };
            if ($reason !== null) {
                $failures[] = ['product_id' => $line['product_id'], 'produk' => $p->name ?? "#{$line['product_id']}", 'alasan' => $reason];
            }
        }
        if ($failures !== []) {
            throw new ApiError('PRODUCT_NOT_SELLABLE', ['produk' => $failures[0]['produk'], 'alasan' => $failures[0]['alasan']], ['lines' => $failures]);
        }
    }

    /** UXD-15, RC-08: never charge a price other than the one shown; every differing line is listed. */
    private static function checkPrices(array $lines, $products): void
    {
        $changed = [];
        foreach ($lines as $line) {
            $price = (int) $products[$line['product_id']]->price;
            if ($price !== $line['expected_price']) {
                $changed[] = ['product_id' => $line['product_id'], 'price' => $price, 'shown' => $line['expected_price']];
            }
        }
        if ($changed !== []) {
            throw new ApiError('PRICE_CHANGED', ['n' => count($changed)], ['lines' => $changed]);
        }
    }

    /** BR-14 under the balance locks: every short line is listed with what is available. */
    private static function checkStock(array $priced, array $balances): void
    {
        $short = [];
        foreach ($priced as $line) {
            $balance = $balances[$line['product']->id] ?? null;
            if ($balance !== null && $line['qty_milli'] > $balance->qty_milli) {
                $short[] = ['product_id' => $line['product']->id, 'produk' => $line['product']->name, 'available_milli' => max(0, $balance->qty_milli)];
            }
        }
        if ($short !== []) {
            throw new ApiError('INSUFFICIENT_STOCK', ['produk' => $short[0]['produk'], 'jumlah' => Qty::format($short[0]['available_milli'])], ['lines' => $short]);
        }
    }

    /**
     * BR-07: applied amounts equal the grand total exactly, at most one cash row, non-cash never above
     * what is still due, cash applied = total − non-cash, tendered ≥ cash applied.
     *
     * @return array{0: list<array{payment_method_id: int, method_name: string, kind: string, amount: int, reference: ?string}>, 1: ?int, 2: int}
     */
    private static function settle(int $grandTotal, array $payments): array
    {
        $methods = DB::table('payment_methods')->whereIn('id', array_column($payments, 'payment_method_id'))->where('is_active', true)->get()->keyBy('id');
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);

        $nonCash = 0;
        $cash = null;
        $applied = [];
        foreach ($payments as $i => $p) {
            $method = $methods[$p['payment_method_id']] ?? null;
            if ($method === null) {
                $fail("payments.$i.payment_method_id", 'Metode pembayaran tidak tersedia.');
            }
            if ($method->requires_reference && $p['reference'] === null) {
                $fail("payments.$i.reference", 'Isi nomor referensi pembayaran.');
            }
            if ($method->kind === 'cash') {
                if ($cash !== null) {
                    $fail("payments.$i.payment_method_id", 'Tunai hanya boleh satu kali.');
                }
                if ($p['tendered'] === null) {
                    $fail("payments.$i.tendered", 'Isi uang diterima.');
                }
                $cash = ['index' => $i, 'method' => $method, 'tendered' => $p['tendered'], 'reference' => $p['reference']];

                continue;
            }
            if ($p['amount'] === null || $p['amount'] <= 0) {
                $fail("payments.$i.amount", 'Isi jumlah pembayaran.');
            }
            $nonCash += $p['amount'];
            if ($nonCash > $grandTotal) {
                $fail("payments.$i.amount", 'Jumlah melebihi sisa tagihan.');
            }
            $applied[] = ['payment_method_id' => $method->id, 'method_name' => $method->name, 'kind' => 'noncash', 'amount' => $p['amount'], 'reference' => $p['reference']];
        }

        $due = $grandTotal - $nonCash;
        if ($cash === null) {
            if ($due !== 0) {
                $fail('payments', 'Jumlah pembayaran belum sama dengan total.');
            }

            return [$applied, null, 0];
        }
        if ($due === 0) {
            $fail("payments.{$cash['index']}.tendered", 'Tagihan sudah lunas tanpa tunai.');
        }
        if ($cash['tendered'] < $due) {
            $fail("payments.{$cash['index']}.tendered", 'Uang diterima kurang dari tagihan.');
        }
        $applied[] = ['payment_method_id' => $cash['method']->id, 'method_name' => $cash['method']->name, 'kind' => 'cash', 'amount' => $due, 'reference' => $cash['reference']];

        return [$applied, $cash['tendered'], $cash['tendered'] - $due];
    }
}
