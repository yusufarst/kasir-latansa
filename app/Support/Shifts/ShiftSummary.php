<?php

namespace App\Support\Shifts;

use App\Models\Shift;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * What the shift screens and the recap show (SCR-SHIFT, SCR-SHIFT-CLOSE, PR-06). The close is blind
 * (BR-09): the expected cash and the difference are revealed once the shift is counted, except to a
 * supervisor (shift.manage) looking at someone else's shift. Until then every figure the expected cash
 * can be worked out from stays hidden too: the cash sales, refunds, cash in and out, the sales total and
 * the non-cash split (KASIR-DEF-004). The opening float is the cashier's own entry and stays visible.
 */
final class ShiftSummary
{
    public static function revealsExpected(Shift $shift, User $viewer): bool
    {
        return $shift->status !== 'OPEN' || ($shift->user_id !== $viewer->id && Permissions::has($viewer, 'shift.manage'));
    }

    /** @return array<string, mixed> */
    public static function for(Shift $shift, User $viewer): array
    {
        $shift->loadMissing(['user:id,name', 'outlet:id,code,name']);
        $closed = $shift->status === 'CLOSED';
        $totals = $closed
            ? ['opening_float' => $shift->opening_float, 'cash_sales' => (int) $shift->cash_sales, 'cash_refunds' => (int) $shift->cash_refunds, 'cash_in' => (int) $shift->cash_in, 'cash_out' => (int) $shift->cash_out, 'expected_cash' => (int) $shift->expected_cash]
            : ShiftCash::totals($shift->id);
        $reveal = self::revealsExpected($shift, $viewer);
        $counted = $shift->counted_cash === null ? null : (int) $shift->counted_cash;
        $blind = fn (mixed $value): mixed => $reveal ? $value : null;

        $sales = DB::table('sales')->where('shift_id', $shift->id)
            ->selectRaw("count(*) FILTER (WHERE status = 'COMPLETED') AS completed, count(*) FILTER (WHERE status = 'VOIDED') AS voided, coalesce(sum(grand_total) FILTER (WHERE status = 'COMPLETED'), 0) AS total")
            ->first();
        $noncash = DB::table('sale_payments as p')->join('sales as s', 's.id', '=', 'p.sale_id')
            ->where('s.shift_id', $shift->id)->where('s.status', 'COMPLETED')->where('p.kind', 'noncash')
            ->groupBy('p.method_name')->orderBy('p.method_name')
            ->selectRaw('p.method_name AS method, sum(p.amount) AS amount')->get()
            ->map(fn ($r) => ['method' => $r->method, 'amount' => (int) $r->amount])->all();

        return [
            'id' => $shift->id,
            'status' => $shift->status,
            'cashier' => $shift->user->name,
            'own' => $shift->user_id === $viewer->id,
            'outlet' => $shift->outlet->name,
            'businessDate' => $shift->business_date?->format('Y-m-d'),
            'openedAt' => $shift->opened_at?->toIso8601String(),
            'countedAt' => $shift->counted_at?->toIso8601String(),
            'closedAt' => $shift->closed_at?->toIso8601String(),
            'closedBy' => $shift->closed_by ? User::query()->whereKey($shift->closed_by)->value('name') : null,
            'openingFloat' => $totals['opening_float'],
            'cashSales' => $blind($totals['cash_sales']),
            'cashRefunds' => $blind($totals['cash_refunds']),
            'cashIn' => $blind($totals['cash_in']),
            'cashOut' => $blind($totals['cash_out']),
            'expectedCash' => $blind($totals['expected_cash']),
            'countedCash' => $counted,
            'firstCountedCash' => $shift->first_counted_cash === null ? null : (int) $shift->first_counted_cash,
            'difference' => $reveal && $counted !== null ? ($closed ? (int) $shift->difference : $counted - $totals['expected_cash']) : null,
            'note' => $shift->close_note,
            'sales' => ['completed' => (int) $sales->completed, 'voided' => (int) $sales->voided, 'total' => $blind((int) $sales->total)],
            'noncash' => $blind($noncash),
        ];
    }
}
