<?php

namespace App\Support\Shifts;

use App\Models\Shift;
use App\Models\User;
use App\Support\ApiError;
use App\Support\Audit;
use App\Support\Commit;
use App\Support\CommitResult;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Shift cash (BR-09, C-11, C-13–C-15, docs/03 §5). Expected cash = opening float + cash applied in
 * the shift's completed sales − cash refunded through the shift + cash in − cash out.
 *
 * Every state change locks the shift row FOR UPDATE, which waits for sales and cash movements
 * writing into it (they hold it FOR SHARE) and refuses new ones once it is COUNTED, so a count sees
 * every committed movement and nothing can slip in between the count and the close. R4: shift.own
 * acts on the user's own shift; another user's needs shift.manage, and the closer is recorded.
 */
final class ShiftCash
{
    public const REASONS = ['tambah_modal', 'setor_owner', 'beli_keperluan', 'lainnya'];

    /**
     * BR-09 totals recomputed from the shift's records.
     *
     * @return array{opening_float: int, cash_sales: int, cash_refunds: int, cash_in: int, cash_out: int, expected_cash: int}
     */
    public static function totals(int $shiftId): array
    {
        $row = DB::selectOne(
            "SELECT s.opening_float,
                (SELECT coalesce(sum(p.amount), 0) FROM sale_payments p JOIN sales x ON x.id = p.sale_id
                  WHERE x.shift_id = s.id AND x.status = 'COMPLETED' AND p.kind = 'cash') AS cash_sales,
                (SELECT coalesce(sum(amount) FILTER (WHERE direction = 'in'), 0) FROM cash_movements WHERE shift_id = s.id) AS cash_in,
                (SELECT coalesce(sum(amount) FILTER (WHERE direction = 'out'), 0) FROM cash_movements WHERE shift_id = s.id) AS cash_out
             FROM shifts s WHERE s.id = ?",
            [$shiftId],
        );
        $totals = [
            'opening_float' => (int) $row->opening_float,
            'cash_sales' => (int) $row->cash_sales,
            'cash_refunds' => self::cashRefunds($shiftId),
            'cash_in' => (int) $row->cash_in,
            'cash_out' => (int) $row->cash_out,
        ];

        return $totals + ['expected_cash' => $totals['opening_float'] + $totals['cash_sales'] - $totals['cash_refunds'] + $totals['cash_in'] - $totals['cash_out']];
    }

    /** Cash refunded through the shift: returns executed in it with a cash refund (BR-11). */
    public static function cashRefunds(int $shiftId): int
    {
        return (int) DB::table('sale_returns')->where('shift_id', $shiftId)->where('refund_kind', 'cash')->sum('refund_amount');
    }

    /** R4 and R1: the user may act on this shift. */
    public static function mayAct(User $user, Shift $shift): bool
    {
        $own = $shift->user_id === $user->id && Permissions::has($user, 'shift.own');

        return ($own || Permissions::has($user, 'shift.manage')) && $user->accessibleOutlets()->contains('id', $shift->outlet_id);
    }

    /**
     * C-11: cash in or out of the user's own OPEN shift. The reply never carries the expected cash: the
     * count is blind (BR-09, KASIR-NEW-05), so the cashier learns only whether the drawer would now be
     * short of what it should hold, for the warning of CASH-SUBMIT.
     *
     * @param  array{client_uuid: string, direction: string, amount: int, reason: string, note: ?string}  $input
     */
    public static function move(User $user, Shift $shift, array $input): CommitResult
    {
        $note = self::clean($input['note'] ?? null);
        if ($input['reason'] === 'lainnya' && $note === null) {
            throw ValidationException::withMessages(['note' => 'Tulis keterangan untuk alasan Lainnya.']);
        }
        $payload = ['shift_id' => $shift->id, 'direction' => $input['direction'], 'amount' => (int) $input['amount'], 'reason' => $input['reason'], 'note' => $note];

        return Commit::run($user, 'shifts.cash-movements.store', $input['client_uuid'], $payload, function () use ($user, $shift, $payload): CommitResult {
            $locked = DB::selectOne('SELECT status, user_id, outlet_id FROM shifts WHERE id = ? FOR SHARE', [$shift->id]);
            if ((int) $locked->user_id !== $user->id) {
                throw new ApiError('FORBIDDEN');
            }
            if ($locked->status === 'COUNTED') {
                throw new ApiError('SHIFT_COUNTED');
            }
            if ($locked->status !== 'OPEN') {
                throw new ApiError('SHIFT_NOT_OPEN');
            }
            $id = DB::table('cash_movements')->insertGetId($payload + ['outlet_id' => $locked->outlet_id, 'user_id' => $user->id, 'created_at' => now()]);
            Audit::record('cash.moved', $shift, ['direction' => $payload['direction'], 'amount' => $payload['amount'], 'reason' => $payload['reason']], null, (int) $locked->outlet_id, $user);

            return new CommitResult(['cash_movement_id' => $id, 'drawer_negative' => self::totals($shift->id)['expected_cash'] < 0], 'cash_movement', $id);
        }, $shift->outlet_id);
    }

    /**
     * C-13: a blind count. The first count is kept; later ones are recounts. Returns the expected cash
     * and the difference, revealed only now.
     *
     * @param  array{client_uuid: string, counted_cash: int, denominations?: ?array<string, int>}  $input
     */
    public static function count(User $user, Shift $shift, array $input): CommitResult
    {
        $payload = ['shift_id' => $shift->id, 'counted_cash' => (int) $input['counted_cash'], 'denominations' => $input['denominations'] ?? null];

        return Commit::run($user, 'shifts.count', $input['client_uuid'], $payload, function () use ($user, $shift, $payload): CommitResult {
            $locked = self::lock($shift->id, ['OPEN', 'COUNTED'], 'SHIFT_NOT_OPEN');
            $expected = self::totals($shift->id)['expected_cash'];
            $seq = (int) DB::table('shift_counts')->where('shift_id', $shift->id)->max('seq') + 1;
            DB::table('shift_counts')->insert([
                'shift_id' => $shift->id, 'seq' => $seq, 'counted_cash' => $payload['counted_cash'], 'expected_cash' => $expected,
                'denominations' => $payload['denominations'] === null ? null : json_encode($payload['denominations']),
                'counted_by' => $user->id, 'created_at' => now(),
            ]);
            DB::table('shifts')->where('id', $shift->id)->update([
                'status' => 'COUNTED',
                'first_counted_cash' => $locked->first_counted_cash ?? $payload['counted_cash'],
                'counted_cash' => $payload['counted_cash'],
                'counted_at' => now(),
                'updated_at' => now(),
            ]);
            $difference = $payload['counted_cash'] - $expected;
            Audit::record($seq === 1 ? 'shift.counted' : 'shift.recounted', $shift, ['counted_cash' => $payload['counted_cash'], 'expected_cash' => $expected, 'difference' => $difference], null, (int) $locked->outlet_id, $user);

            return new CommitResult(['seq' => $seq, 'counted_cash' => $payload['counted_cash'], 'expected_cash' => $expected, 'difference' => $difference], 'shift', $shift->id);
        }, $shift->outlet_id);
    }

    /** C-14: back to selling; the counts are kept. */
    public static function resume(User $user, Shift $shift, string $clientUuid): CommitResult
    {
        return Commit::run($user, 'shifts.resume', $clientUuid, ['shift_id' => $shift->id], function () use ($user, $shift): CommitResult {
            $locked = self::lock($shift->id, ['COUNTED'], 'DOCUMENT_STATE');
            DB::table('shifts')->where('id', $shift->id)->update(['status' => 'OPEN', 'updated_at' => now()]);
            Audit::record('shift.resumed', $shift, [], null, (int) $locked->outlet_id, $user);

            return new CommitResult(['shift_id' => $shift->id], 'shift', $shift->id);
        }, $shift->outlet_id);
    }

    /**
     * C-15: freezes the BR-09 totals against the latest count and closes the shift; a difference
     * needs a note.
     *
     * @param  array{client_uuid: string, note: ?string}  $input
     */
    public static function close(User $user, Shift $shift, array $input): CommitResult
    {
        $note = self::clean($input['note'] ?? null);
        $payload = ['shift_id' => $shift->id, 'note' => $note];

        return Commit::run($user, 'shifts.close', $input['client_uuid'], $payload, function () use ($user, $shift, $note): CommitResult {
            $locked = self::lock($shift->id, ['COUNTED'], 'DOCUMENT_STATE');
            $totals = self::totals($shift->id);
            $difference = (int) $locked->counted_cash - $totals['expected_cash'];
            if ($difference !== 0 && $note === null) {
                throw ValidationException::withMessages(['note' => 'Tulis catatan selisih.']);
            }
            DB::table('shifts')->where('id', $shift->id)->update([
                'cash_sales' => $totals['cash_sales'], 'cash_refunds' => $totals['cash_refunds'],
                'cash_in' => $totals['cash_in'], 'cash_out' => $totals['cash_out'],
                'expected_cash' => $totals['expected_cash'], 'difference' => $difference,
                'close_note' => $note, 'status' => 'CLOSED', 'closed_at' => now(), 'closed_by' => $user->id, 'updated_at' => now(),
            ]);
            Audit::record('shift.closed', $shift, ['expected_cash' => $totals['expected_cash'], 'counted_cash' => (int) $locked->counted_cash, 'difference' => $difference], null, (int) $locked->outlet_id, $user);

            return new CommitResult(['shift_id' => $shift->id, 'difference' => $difference], 'shift', $shift->id);
        }, $shift->outlet_id);
    }

    /** Locks the shift for a state change and checks its status. */
    private static function lock(int $shiftId, array $statuses, string $error): object
    {
        $locked = DB::selectOne('SELECT id, status, outlet_id, first_counted_cash, counted_cash FROM shifts WHERE id = ? FOR UPDATE', [$shiftId]);
        if ($locked === null || ! in_array($locked->status, $statuses, true)) {
            throw $error === 'DOCUMENT_STATE'
                ? new ApiError('DOCUMENT_STATE', ['status' => self::statusLabel($locked?->status)])
                : new ApiError($error);
        }

        return $locked;
    }

    private static function statusLabel(?string $status): string
    {
        return match ($status) {
            'OPEN' => 'dibuka kembali',
            'CLOSED' => 'ditutup',
            default => 'berubah',
        };
    }

    private static function clean(?string $value): ?string
    {
        $value = $value === null ? null : trim(preg_replace('/\s+/u', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }
}
