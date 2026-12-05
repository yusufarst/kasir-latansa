import type { ReactNode } from 'react';

import { Difference } from '@/components/shifts/shift-status';
import { formatMoney } from '@/lib/format';
import { cn } from '@/lib/utils';

/** The shift summary as returned by App\Support\Shifts\ShiftSummary (money in integer rupiah). */
export type ShiftSummary = {
    id: number;
    status: 'OPEN' | 'COUNTED' | 'CLOSED';
    cashier: string;
    own: boolean;
    outlet: string;
    businessDate: string | null;
    openedAt: string;
    countedAt: string | null;
    closedAt: string | null;
    closedBy: string | null;
    openingFloat: number;
    cashSales: number;
    cashRefunds: number;
    cashIn: number;
    cashOut: number;
    expectedCash: number | null;
    countedCash: number | null;
    firstCountedCash: number | null;
    difference: number | null;
    note: string | null;
    sales: { completed: number; voided: number; total: number };
    noncash: { method: string; amount: number }[];
};

export function Row({
    label,
    children,
    strong = false,
    testId,
}: {
    label: string;
    children: ReactNode;
    strong?: boolean;
    testId?: string;
}) {
    return (
        <div className={cn('flex items-baseline justify-between gap-4 py-1.5', strong && 'font-semibold')}>
            <dt className="text-sm text-muted-foreground">{label}</dt>
            <dd data-testid={testId} className="tabular text-right">
                {children}
            </dd>
        </div>
    );
}

/**
 * The BR-09 breakdown. The expected cash and the difference appear only when the server revealed them
 * (after the count, or to a supervisor); until then the blind count is explained, never guessed.
 */
export function CashFigures({ shift }: { shift: ShiftSummary }) {
    return (
        <dl className="divide-y">
            <Row label="Modal awal">{formatMoney(shift.openingFloat)}</Row>
            <Row label="Penjualan tunai">{formatMoney(shift.cashSales)}</Row>
            {shift.cashRefunds > 0 && <Row label="Retur tunai">{formatMoney(-shift.cashRefunds)}</Row>}
            {shift.cashIn > 0 && <Row label="Kas masuk">{formatMoney(shift.cashIn)}</Row>}
            {shift.cashOut > 0 && <Row label="Kas keluar">{formatMoney(-shift.cashOut)}</Row>}
            {shift.expectedCash !== null && (
                <Row label="Seharusnya di laci" strong testId="expected-cash">
                    {formatMoney(shift.expectedCash)}
                </Row>
            )}
            {shift.countedCash !== null && (
                <Row label="Hasil hitung" testId="counted-cash">
                    {formatMoney(shift.countedCash)}
                </Row>
            )}
            {shift.firstCountedCash !== null && shift.firstCountedCash !== shift.countedCash && (
                <Row label="Hitungan pertama">{formatMoney(shift.firstCountedCash)}</Row>
            )}
            {shift.difference !== null && (
                <Row label="Selisih" strong testId="difference">
                    <Difference value={shift.difference} />
                </Row>
            )}
        </dl>
    );
}

export function NoncashLine({ shift }: { shift: ShiftSummary }) {
    if (shift.noncash.length === 0) return null;
    return (
        <p className="text-sm text-muted-foreground">
            Non-tunai: {shift.noncash.map((n) => `${n.method} ${formatMoney(n.amount)}`).join(' · ')}
        </p>
    );
}
