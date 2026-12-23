import { Head, Link } from '@inertiajs/react';
import type { ReactNode } from 'react';

import { PageBody, PageHeader } from '@/components/app/page-header';
import { PrintRecap } from '@/components/shifts/print-recap';
import { CashFigures, Hidden, NoncashLine, Row, type ShiftSummary } from '@/components/shifts/shift-figures';
import { Difference, StatusBadge } from '@/components/shifts/shift-status';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate, formatDateTimeCompact, formatMoney } from '@/lib/format';
import { SALE_STATUS_LABEL, type SaleStatus } from '@/lib/sales';
import { reasonLabel } from '@/lib/shift';
import { show as saleShow } from '@/routes/sales';
import { edit as closeEdit } from '@/routes/shifts/close';

type Movement = {
    id: number;
    direction: 'in' | 'out';
    amount: number;
    reason: string;
    note: string | null;
    at: string;
    user: string;
};

/** The amount is null until the cash of the shift is counted (BR-09). */
type ShiftSale = { id: number; number: string; status: SaleStatus; total: number | null; at: string };

type Count = { seq: number; counted: number; expected: number; at: string; user: string };

type Props = {
    shift: ShiftSummary;
    cashMovements: Movement[];
    counts: Count[];
    sales: ShiftSale[];
    can: { close: boolean; print: boolean };
};

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section aria-label={title} className="rounded-lg border bg-card p-4 md:p-5">
            <h2 className="text-title-section mb-2">{title}</h2>
            {children}
        </section>
    );
}

/** SCR-SHIFT, Detail shift: totals, cash movements and counts; Cetak rekap once closed. */
export default function ShiftShow({ shift, cashMovements, counts, sales, can }: Props) {
    const context = `${shift.cashier} · ${shift.outlet} · ${shift.businessDate ? formatDate(shift.businessDate) : ''}`;

    return (
        <PageBody width="reading">
            <Head title={`Shift ${shift.id}`} />
            <PageHeader
                title={`Shift ${shift.id}`}
                context={
                    <span className="flex flex-wrap items-center gap-2">
                        <span>{context}</span>
                        <StatusBadge status={shift.status} />
                    </span>
                }
                actions={
                    <>
                        {can.close && (
                            <Button asChild size="lg">
                                <Link href={closeEdit.url({ shift: shift.id })} data-action="SHIFT-CLOSE">
                                    Tutup shift
                                </Link>
                            </Button>
                        )}
                        {can.print && <PrintRecap shiftId={shift.id} action="SHIFT-PRINT" />}
                    </>
                }
            />

            <div className="grid gap-4 lg:grid-cols-2">
                <Section title="Uang tunai">
                    <CashFigures shift={shift} />
                    {shift.expectedCash === null && (
                        <p className="mt-3 text-sm text-muted-foreground">
                            Penjualan tunai, kas masuk dan keluar, dan uang yang seharusnya ada di laci muncul setelah
                            uang dihitung (hitungan buta).
                        </p>
                    )}
                    {shift.note && (
                        <p className="mt-3 text-sm">
                            <span className="font-medium">Catatan selisih: </span>
                            <span className="break-words whitespace-pre-line">{shift.note}</span>
                        </p>
                    )}
                </Section>

                <Section title="Transaksi">
                    <dl className="divide-y">
                        <Row label="Buka">{formatDateTimeCompact(shift.openedAt)}</Row>
                        {shift.closedAt && <Row label="Tutup">{formatDateTimeCompact(shift.closedAt)}</Row>}
                        {shift.closedBy && shift.closedBy !== shift.cashier && (
                            <Row label="Ditutup oleh">{shift.closedBy}</Row>
                        )}
                        <Row label="Transaksi selesai">{shift.sales.completed}</Row>
                        {shift.sales.voided > 0 && <Row label="Dibatalkan">{shift.sales.voided}</Row>}
                        <Row label="Total penjualan" testId="sales-total">
                            {shift.sales.total === null ? <Hidden /> : formatMoney(shift.sales.total)}
                        </Row>
                    </dl>
                    <div className="mt-3">
                        <NoncashLine shift={shift} />
                    </div>
                </Section>

                {sales.length > 0 && (
                    <Section title="Daftar transaksi">
                        <ul className="divide-y" data-testid="shift-sales">
                            {sales.map((s) => (
                                <li key={s.id}>
                                    <Link
                                        href={saleShow.url({ number: s.number })}
                                        data-action="SHIFT-OPEN-SALE"
                                        className="flex min-h-11 items-center justify-between gap-4 py-2 text-sm"
                                    >
                                        <span className="min-w-0">
                                            <span className="tabular block font-medium">{s.number}</span>
                                            <span className="block text-xs text-muted-foreground">
                                                {formatDateTimeCompact(s.at)}
                                            </span>
                                        </span>
                                        <span className="flex shrink-0 items-center gap-2">
                                            {s.status === 'VOIDED' && (
                                                <Badge className="border-transparent bg-muted text-muted-foreground">
                                                    {SALE_STATUS_LABEL.VOIDED}
                                                </Badge>
                                            )}
                                            {s.total !== null && (
                                                <span className="tabular">{formatMoney(s.total)}</span>
                                            )}
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                        {shift.sales.completed + shift.sales.voided > sales.length && (
                            <p className="mt-2 text-xs text-muted-foreground">
                                Menampilkan {sales.length} transaksi terakhir.
                            </p>
                        )}
                    </Section>
                )}

                <Section title="Kas masuk dan keluar">
                    {shift.status === 'OPEN' ? (
                        <p className="text-sm text-muted-foreground">
                            Catatan kas masuk dan keluar muncul setelah uang dihitung.
                        </p>
                    ) : cashMovements.length === 0 ? (
                        <p className="text-sm text-muted-foreground">Belum ada kas masuk atau keluar.</p>
                    ) : (
                        <ul className="divide-y">
                            {cashMovements.map((m) => (
                                <li key={m.id} className="flex items-start justify-between gap-4 py-2 text-sm">
                                    <span className="min-w-0">
                                        <span className="block font-medium">
                                            Kas {m.direction === 'in' ? 'masuk' : 'keluar'} · {reasonLabel(m.reason)}
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            {formatDateTimeCompact(m.at)} · {m.user}
                                        </span>
                                        {m.note && <span className="block break-words">{m.note}</span>}
                                    </span>
                                    <span className="tabular shrink-0">
                                        {m.direction === 'in' ? '' : '-'}
                                        {formatMoney(m.amount)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </Section>

                {counts.length > 0 && (
                    <Section title="Hitungan uang">
                        <ol className="divide-y">
                            {counts.map((c) => (
                                <li key={c.seq} className="flex items-start justify-between gap-4 py-2 text-sm">
                                    <span className="min-w-0">
                                        <span className="block font-medium">
                                            {c.seq === 1 ? 'Hitungan pertama' : `Hitung ulang ke-${c.seq - 1}`}
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            {formatDateTimeCompact(c.at)} · {c.user}
                                        </span>
                                    </span>
                                    <span className="text-right">
                                        <span className="tabular block">{formatMoney(c.counted)}</span>
                                        <span className="block text-xs">
                                            <Difference value={c.counted - c.expected} />
                                        </span>
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </Section>
                )}
            </div>
        </PageBody>
    );
}

ShiftShow.layout = { title: 'Shift' };
