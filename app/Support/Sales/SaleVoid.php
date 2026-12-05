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
use App\Support\Stock\StockLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Void, commit C-02 (BR-10, docs/03 §5): the whole sale is cancelled while its shift is OPEN and it
 * has no returns. Locks: the sale FOR UPDATE, its shift FOR SHARE (a close waits; a closed or
 * counted shift refuses), the tracked balances, then the approval token. Tracked stock comes back
 * at the line's cost snapshot as SALE_VOID movements; the sale's cash leaves its shift's expected
 * cash because only COMPLETED sales count (BR-09). The sale's lines and payments are never changed.
 */
final class SaleVoid
{
    public const ACTION = 'sales.void';

    public const REASONS = ['salah_input', 'pelanggan_batal', 'pembayaran_gagal', 'lainnya'];

    /** @param  array{client_uuid: string, reason: string, note?: ?string, approval_token?: ?string}  $input */
    public static function run(User $user, Outlet $outlet, Sale $sale, array $input): CommitResult
    {
        $note = self::clean($input['note'] ?? null);
        if ($input['reason'] === 'lainnya' && $note === null) {
            throw ValidationException::withMessages(['note' => 'Tulis alasan pembatalan.']);
        }
        $token = $input['approval_token'] ?? null;
        $needsToken = Approvals::required($user, self::ACTION, $token, $outlet);
        $payload = ['sale_id' => $sale->id, 'reason' => $input['reason'], 'note' => $note];

        return Commit::run($user, self::ACTION, $input['client_uuid'], $payload, function () use ($user, $outlet, $sale, $payload, $needsToken, $token): CommitResult {
            // (a) the sale
            $locked = DB::selectOne('SELECT id, status, shift_id, number FROM sales WHERE id = ? AND outlet_id = ? FOR UPDATE', [$sale->id, $outlet->id]);
            if ($locked === null) {
                throw new ApiError('NOT_FOUND');
            }
            if ($locked->status !== 'COMPLETED') {
                throw new ApiError('VOID_NOT_ALLOWED', ['alasan' => 'transaksi sudah dibatalkan']);
            }
            if (DB::table('sale_returns')->where('sale_id', $sale->id)->exists()) {
                throw new ApiError('VOID_NOT_ALLOWED', ['alasan' => 'sudah ada retur']);
            }
            // (b) its shift, shared: it must still be OPEN
            $shift = DB::selectOne('SELECT status FROM shifts WHERE id = ? FOR SHARE', [$locked->shift_id]);
            if ($shift->status !== 'OPEN') {
                throw new ApiError('VOID_NOT_ALLOWED', ['alasan' => $shift->status === 'COUNTED' ? 'shift transaksi ini sedang ditutup' : 'shift transaksi ini sudah ditutup']);
            }
            // (c) the tracked balances
            $lines = DB::table('sale_lines')->where('sale_id', $sale->id)->orderBy('line_no')->get();
            $tracked = $lines->where('track_stock', true);
            $balances = StockLedger::lock($outlet->id, $tracked->pluck('product_id')->map(fn ($id) => (int) $id)->all());
            // (d) the approval token
            $approverId = $needsToken ? Approvals::consume($token, self::ACTION, ['sale_id' => $sale->id], $user, $outlet->id) : null;

            $businessDate = BusinessTime::date();
            foreach ($tracked as $line) {
                StockLedger::move($outlet->id, (int) $line->product_id, $balances[(int) $line->product_id], (int) $line->qty_milli, (int) $line->cost_amount, [
                    'type' => 'SALE_VOID', 'source_type' => 'sale_line', 'source_id' => (int) $line->id,
                    'document_number' => $locked->number, 'user_id' => $user->id, 'business_date' => $businessDate,
                ]);
            }
            DB::table('sales')->where('id', $sale->id)->update([
                'status' => 'VOIDED', 'voided_at' => now(), 'voided_by' => $user->id, 'void_approved_by' => $approverId,
                'void_reason' => $payload['reason'], 'void_note' => $payload['note'], 'updated_at' => now(),
            ]);
            Audit::record('sale.voided', $sale, ['reason' => $payload['reason']], $locked->number, $outlet->id, $user, $approverId);

            return new CommitResult(['sale_id' => $sale->id, 'number' => $locked->number, 'status' => 'VOIDED'], 'sale', $sale->id);
        }, $outlet->id);
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }
}
