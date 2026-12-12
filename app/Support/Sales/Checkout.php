<?php

namespace App\Support\Sales;

use App\Models\Outlet;
use App\Models\Sale;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Approvals\Approvals;
use App\Support\Audit;
use App\Support\BusinessTime;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Money;
use App\Support\Numbering;
use App\Support\Permissions;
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
 * compared, RC-08), payment method ids, non-cash amounts, cash tendered, references and the
 * requested discount (type and value): prices, amounts, costs, totals, the discount amount and its
 * allocation, change, the cashier, the outlet, the shift, the number and the time all come from the
 * server.
 *
 * Discount (CAP-22, BR-04, D-04): `amount` is whole rupiah; `percent` is stored and sent as basis
 * points (percent × 100, so 12,5 % = 1250), which keeps two decimals as an exact integer and feeds
 * Money::percent without floats. The amount is `round(subtotal × bp ÷ 10000)` or the rupiah value,
 * never above the subtotal, and is spread over the lines by Money::allocate (floors, then the
 * leftover rupiah to the largest fractions, ties to the earlier line). A holder of pos.discount
 * discounts directly; anyone else needs an approval token for exactly this type and value and this
 * cart (the merged lines with their quantities and the prices shown), consumed
 * at step (d) of docs/03 §5 in the same transaction. KASIR_DISCOUNT=off refuses any discount (R7).
 */
final class Checkout
{
    public const ACTION = 'pos.checkout';

    /** The approval a Kasir needs for a discount (permissions.json approvals.actions). */
    public const APPROVAL = 'pos.discount';

    /** 100 % in basis points. */
    public const MAX_PERCENT_BP = 10_000;

    /**
     * @param  array{client_uuid: string, lines: list<array{product_id: int, qty_milli: int, expected_price: int}>, payments: list<array{payment_method_id: int, amount?: ?int, tendered?: ?int, reference?: ?string}>, discount?: ?array{type?: string, value?: int}, approval_token?: ?string}  $input
     */
    public static function run(User $user, Outlet $outlet, array $input): CommitResult
    {
        [$lines, $payments] = [self::aggregate($input['lines']), self::normalisePayments($input['payments'])];
        $discount = self::normaliseDiscount($input['discount'] ?? null);
        $token = $input['approval_token'] ?? null;
        // A holder of pos.discount discounts on their own; anyone else needs the token, checked again
        // inside the transaction, where it is consumed.
        $approval = false;
        if ($discount !== null) {
            if (! Permissions::flagOn('KASIR_DISCOUNT')) {
                throw new ApiError('FORBIDDEN');
            }
            $approval = ! Permissions::has($user, self::APPROVAL);
            // A resubmitted key replays (or conflicts) without a token: it never reaches the work.
            if ($approval && ! self::recorded($user, $input['client_uuid'])) {
                Approvals::required($user, self::APPROVAL, $token, $outlet);
            }
        }
        // The token is not part of the payload: a lost answer is retried with the same key whatever
        // approval backs it. A checkout without a discount keeps its earlier payload shape.
        $payload = ['outlet_id' => $outlet->id, 'lines' => $lines, 'payments' => $payments] + ($discount !== null ? ['discount' => $discount] : []);

        return Commit::run($user, self::ACTION, $input['client_uuid'], $payload, fn () => self::commit($user, $outlet, $lines, $payments, $discount, $token, $approval), $outlet->id);
    }

    private static function recorded(User $user, string $clientUuid): bool
    {
        return DB::table('idempotency_keys')->where('key', $clientUuid)->where('user_id', $user->id)->where('action', self::ACTION)->exists();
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
     * @param  array{type: string, value: int}|null  $discount
     * @param  bool  $approval  the user may not discount on their own: the token is consumed, and missing or wrong refuses
     */
    private static function commit(User $user, Outlet $outlet, array $lines, array $payments, ?array $discount, ?string $token, bool $approval): CommitResult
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
        // BR-04, BR-06: the discount on the locked prices, spread over the lines; grand total = subtotal − discount.
        $discountAmount = $discount === null ? 0 : self::discountAmount($discount, $subtotal);
        $grandTotal = $subtotal - $discountAmount;
        if ($grandTotal <= 0) {
            throw ValidationException::withMessages($discount === null
                ? ['lines' => 'Total belanja harus lebih dari Rp0.']
                : ['discount.value' => 'Diskon tidak boleh menghabiskan seluruh total.']);
        }
        $shares = Money::allocate($discountAmount, array_column($priced, 'line_amount'));

        [$applied, $tendered, $change] = self::settle($grandTotal, $payments);

        // (c) balances of the tracked products, in ascending product_id.
        $tracked = array_values(array_filter($productIds, fn ($id) => (bool) $products[$id]->track_stock));
        $balances = StockLedger::lock($outlet->id, $tracked);
        $allowNegative = (bool) DB::table('outlets')->where('id', $outlet->id)->value('allow_negative_stock');
        if (! $allowNegative) {
            self::checkStock($priced, $balances);
        }

        // (d) the discount approval token, single use, bound to this type and value.
        $approverId = $discount !== null && $approval
            ? Approvals::consume($token, self::APPROVAL, ['discount_type' => $discount['type'], 'discount_value' => $discount['value'], 'lines' => $lines], $user, $outlet->id)
            : null;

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
            'discount_type' => $discount['type'] ?? null,
            'discount_input' => $discount['value'] ?? null,
            'discount_amount' => $discountAmount,
            'discount_approved_by' => $approverId,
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
                'discount_amount' => $shares[$i],
                'net_amount' => $line['line_amount'] - $shares[$i],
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
            'subtotal' => $subtotal,
            'discount' => $discountAmount,
            'grand_total' => $grandTotal,
            'lines' => count($priced),
            'payments' => array_map(fn ($p) => ['method' => $p['method_name'], 'amount' => $p['amount']], $applied),
        ], $number, $outlet->id, $user);
        if ($discount !== null) {
            Audit::record('sale.discounted', $sale, [
                'type' => $discount['type'],
                'input' => $discount['value'],
                'amount' => $discountAmount,
                'subtotal' => $subtotal,
                'approved' => $approverId !== null,
            ], $number, $outlet->id, $user, $approverId);
        }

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

    /**
     * The requested discount as `{type, value}`, or null when none was asked for (an absent or empty
     * object). Only the two types of D-04 exist; the value is rupiah or basis points.
     *
     * @return array{type: string, value: int}|null
     */
    private static function normaliseDiscount(mixed $discount): ?array
    {
        if (! is_array($discount) || ! isset($discount['type']) || ! isset($discount['value'])) {
            return null;
        }
        $type = (string) $discount['type'];
        if (! in_array($type, ['amount', 'percent'], true)) {
            throw ValidationException::withMessages(['discount.type' => 'Jenis diskon tidak valid.']);
        }

        return ['type' => $type, 'value' => (int) $discount['value']];
    }

    /**
     * BR-04: the discount in whole rupiah, above Rp0 and never above the subtotal.
     *
     * @param  array{type: string, value: int}  $discount
     */
    private static function discountAmount(array $discount, int $subtotal): int
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['discount.value' => $message]);
        if ($discount['value'] < 1) {
            $fail('Isi nilai diskon.');
        }
        if ($discount['type'] === 'percent') {
            if ($discount['value'] > self::MAX_PERCENT_BP) {
                $fail('Diskon melebihi subtotal.');
            }
            $amount = Money::percent($subtotal, $discount['value']);
        } else {
            $amount = $discount['value'];
        }
        if ($amount > $subtotal) {
            $fail('Diskon melebihi subtotal.');
        }
        if ($amount < 1) {
            $fail('Diskon harus lebih dari Rp0.');
        }

        return $amount;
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
