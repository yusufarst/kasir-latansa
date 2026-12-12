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
use App\Support\Qty;
use App\Support\Stock\StockLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Return, commit C-03 (BR-11, BR-12, docs/03 §5). Locks: the sale FOR UPDATE (returns of one sale
 * serialise here, so returned quantities never exceed the sold ones), the initiator's own OPEN shift
 * FOR SHARE (the refund leaves that drawer), the balances of the restocked tracked lines, the
 * approval token and the RT number. Amounts and cost portions follow BR-12: `mulDiv(N, r, Q)`, and
 * the return that reaches Q takes the exact remainder; restocked lines put their cost portion back.
 */
final class SaleReturn
{
    public const ACTION = 'sales.return';

    public const REASONS = ['rusak', 'salah_barang', 'berubah_pikiran', 'kedaluwarsa', 'lainnya'];

    /**
     * @param  array{client_uuid: string, lines: list<array{sale_line_id: int, qty_milli: int, restock?: bool}>, reason: string, note?: ?string, refund_method_id: int, approval_token?: ?string}  $input
     */
    public static function run(User $user, Outlet $outlet, Sale $sale, array $input): CommitResult
    {
        $note = self::clean($input['note'] ?? null);
        if ($input['reason'] === 'lainnya' && $note === null) {
            throw ValidationException::withMessages(['note' => 'Tulis alasan retur.']);
        }
        $lines = [];
        foreach (array_values($input['lines']) as $i => $line) {
            $id = (int) $line['sale_line_id'];
            if ((int) $line['qty_milli'] === 0) {
                continue; // a line left at 0 is not returned
            }
            if (isset($lines[$id])) {
                throw ValidationException::withMessages(["lines.$i.sale_line_id" => 'Baris yang sama hanya boleh sekali.']);
            }
            $lines[$id] = ['sale_line_id' => $id, 'qty_milli' => (int) $line['qty_milli'], 'restock' => (bool) ($line['restock'] ?? $input['reason'] !== 'rusak'), 'index' => $i];
        }
        if ($lines === []) {
            throw ValidationException::withMessages(['lines' => 'Isi jumlah retur minimal satu barang.']);
        }
        ksort($lines);
        $token = $input['approval_token'] ?? null;
        $needsToken = Approvals::required($user, self::ACTION, $token, $outlet);
        $payload = [
            'sale_id' => $sale->id, 'reason' => $input['reason'], 'note' => $note, 'refund_method_id' => (int) $input['refund_method_id'],
            'lines' => array_values(array_map(fn ($l) => array_diff_key($l, ['index' => 0]), $lines)),
        ];

        return Commit::run($user, 'sales.returns.store', $input['client_uuid'], $payload, function () use ($user, $outlet, $sale, $payload, $lines, $needsToken, $token): CommitResult {
            // (a) the sale
            $locked = DB::selectOne('SELECT id, status, number FROM sales WHERE id = ? AND outlet_id = ? FOR UPDATE', [$sale->id, $outlet->id]);
            if ($locked === null) {
                throw new ApiError('NOT_FOUND');
            }
            if ($locked->status !== 'COMPLETED') {
                throw new ApiError('DOCUMENT_STATE', ['status' => 'dibatalkan']);
            }
            // (b) the initiator's own shift at this outlet, shared
            $shift = DB::selectOne("SELECT id, status FROM shifts WHERE user_id = ? AND outlet_id = ? AND status IN ('OPEN', 'COUNTED') FOR SHARE", [$user->id, $outlet->id]);
            if ($shift === null) {
                throw new ApiError('SHIFT_NOT_OPEN');
            }
            if ($shift->status === 'COUNTED') {
                throw new ApiError('SHIFT_COUNTED');
            }

            $method = DB::table('payment_methods')->where('id', $payload['refund_method_id'])->where('is_active', true)->first();
            if ($method === null) {
                throw ValidationException::withMessages(['refund_method_id' => 'Metode pengembalian tidak tersedia.']);
            }

            // Lines and what earlier returns already took, read under the sale lock.
            $saleLines = DB::table('sale_lines as l')->join('products as p', 'p.id', '=', 'l.product_id')->join('units as u', 'u.id', '=', 'p.unit_id')
                ->where('l.sale_id', $sale->id)->get(['l.*', 'u.allows_decimal'])->keyBy('id');
            $taken = DB::table('sale_return_lines')->whereIn('sale_line_id', array_keys($lines))
                ->groupBy('sale_line_id')->selectRaw('sale_line_id, sum(amount) AS amount, sum(cost_amount) AS cost')->get()->keyBy('sale_line_id');

            $resolved = [];
            $errors = [];
            foreach ($lines as $id => $line) {
                $sl = $saleLines[$id] ?? null;
                if ($sl === null) {
                    $errors["lines.{$line['index']}.sale_line_id"] = 'Barang tidak ada di transaksi ini.';

                    continue;
                }
                $left = (int) $sl->qty_milli - (int) $sl->returned_qty_milli;
                if ($line['qty_milli'] < 0 || $line['qty_milli'] > $left) {
                    throw new ApiError('RETURN_EXCEEDS', ['jumlah' => Qty::format(max(0, $left)).' '.$sl->unit_code], ['sale_line_id' => $id, 'left_milli' => $left]);
                }
                if (! $sl->allows_decimal && ! Qty::isWhole($line['qty_milli'])) {
                    $errors["lines.{$line['index']}.qty_milli"] = 'Jumlah tidak valid.';

                    continue;
                }
                // BR-12: proportional, and the return that reaches the sold quantity takes the exact remainder.
                $reachesAll = $line['qty_milli'] === $left;
                $amount = $reachesAll ? (int) $sl->net_amount - (int) ($taken[$id]->amount ?? 0) : Money::mulDiv((int) $sl->net_amount, $line['qty_milli'], (int) $sl->qty_milli);
                $cost = $reachesAll ? (int) $sl->cost_amount - (int) ($taken[$id]->cost ?? 0) : Money::mulDiv((int) $sl->cost_amount, $line['qty_milli'], (int) $sl->qty_milli);
                $resolved[] = ['line' => $sl, 'qty' => $line['qty_milli'], 'amount' => $amount, 'cost' => $cost, 'restock' => $line['restock'] && $sl->track_stock];
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            // (c) balances of the restocked lines, (d) the token, (e) the number
            $restocked = array_values(array_filter($resolved, fn ($r) => $r['restock']));
            $balances = StockLedger::lock($outlet->id, array_map(fn ($r) => (int) $r['line']->product_id, $restocked));
            $approverId = $needsToken ? Approvals::consume($token, self::ACTION, self::approvalBinds($sale->id, $payload), $user, $outlet->id) : null;
            $businessDate = BusinessTime::date();
            $number = Numbering::next($outlet->id, $outlet->code, 'RT', $businessDate);

            $refund = array_sum(array_column($resolved, 'amount'));
            $returnId = DB::table('sale_returns')->insertGetId([
                'outlet_id' => $outlet->id, 'sale_id' => $sale->id, 'shift_id' => $shift->id, 'user_id' => $user->id,
                'number' => $number, 'business_date' => $businessDate, 'reason' => $payload['reason'], 'note' => $payload['note'],
                'refund_method_id' => $method->id, 'refund_method_name' => $method->name, 'refund_kind' => $method->kind,
                'refund_amount' => $refund, 'approved_by' => $approverId, 'created_at' => now(),
            ]);
            foreach ($resolved as $r) {
                $lineId = DB::table('sale_return_lines')->insertGetId([
                    'sale_return_id' => $returnId, 'sale_line_id' => $r['line']->id, 'qty_milli' => $r['qty'],
                    'amount' => $r['amount'], 'cost_amount' => $r['cost'], 'restock' => $r['restock'],
                ]);
                DB::update('UPDATE sale_lines SET returned_qty_milli = returned_qty_milli + ? WHERE id = ?', [$r['qty'], $r['line']->id]);
                if ($r['restock']) {
                    StockLedger::move($outlet->id, (int) $r['line']->product_id, $balances[(int) $r['line']->product_id], $r['qty'], $r['cost'], [
                        'type' => 'RETURN', 'source_type' => 'sale_return_line', 'source_id' => $lineId,
                        'document_number' => $number, 'user_id' => $user->id, 'business_date' => $businessDate,
                    ]);
                }
            }
            Audit::record('sale.returned', $sale, ['return' => $number, 'refund' => $refund, 'method' => $method->name, 'reason' => $payload['reason']], $locked->number, $outlet->id, $user, $approverId);

            return new CommitResult(['return_id' => $returnId, 'number' => $number, 'refund_amount' => $refund, 'refund_kind' => $method->kind, 'refund_method' => $method->name], 'sale_return', $returnId);
        }, $outlet->id);
    }

    /** BR-11: cash if the sale had cash, otherwise its first non-cash method. */
    public static function defaultRefundMethod(int $saleId): ?int
    {
        $payments = DB::table('sale_payments')->where('sale_id', $saleId)->orderBy('id')->get(['payment_method_id', 'kind']);

        return (int) ($payments->firstWhere('kind', 'cash')->payment_method_id ?? $payments->first()->payment_method_id ?? 0) ?: null;
    }

    /**
     * The binds of the sales.return approval: the sale, the refund method and the returned lines as
     * they are recorded (zero lines left out, restock resolved), so a token backs exactly this return.
     *
     * @param  array{refund_method_id: int, lines: list<array{sale_line_id: int, qty_milli: int, restock: bool}>}  $payload
     * @return array{sale_id: int, refund_method_id: int, lines: list<array{sale_line_id: int, qty_milli: int, restock: bool}>}
     */
    public static function approvalBinds(int $saleId, array $payload): array
    {
        return ['sale_id' => $saleId, 'refund_method_id' => $payload['refund_method_id'], 'lines' => $payload['lines']];
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }
}
