import { Head, Link } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import { type ReactNode, useState } from 'react';

import { PageBody, PageHeader } from '@/components/app/page-header';
import type { Approver } from '@/components/approvals/approval-dialog';
import { VoidDialog } from '@/components/sales/void-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTime, formatMoney, formatQty } from '@/lib/format';
import { useCan } from '@/lib/permissions';
import { withPaperWidth } from '@/lib/device';
import { printUrl } from '@/lib/print';
import { returnReasonLabel, SALE_STATUS_LABEL, type SaleStatus, voidReasonLabel } from '@/lib/sales';
import { cn } from '@/lib/utils';
import { index as posIndex } from '@/routes/pos';
import { index as salesIndex, receipt } from '@/routes/sales';
import { create as returnCreate } from '@/routes/sales/returns';
import { receipt as returnReceipt } from '@/routes/returns';
import { show as shiftShow } from '@/routes/shifts';

type Line = {
    id: number;
    name: string;
    code: string;
    unit: string;
    qtyMilli: number;
    price: number;
    /** Before the discount (line amount); `amount` is after it and what a return refunds from. */
    gross: number;
    amount: number;
    returnedMilli: number;
};
type Payment = { method: string; kind: 'cash' | 'noncash'; amount: number; reference: string | null };
type Return = { number: string; refund: number; method: string; reason: string; at: string; user: string };

type Props = {
    sale: {
        id: number;
        number: string;
        status: SaleStatus;
        at: string | null;
        cashier: string | null;
        subtotal: number;
        discount: number;
        discountApprover: string | null;
        total: number;
        tendered: number | null;
        change: number;
        voidReason: string | null;
        voidNote: string | null;
        voidedAt: string | null;
        shiftId: number;
        shiftStatus: 'OPEN' | 'COUNTED' | 'CLOSED';
        lines: Line[];
        payments: Payment[];
        returns: Return[];
    };
    can: {
        reprint: boolean;
        return: boolean;
        returnNeedsShift: boolean;
        void: boolean;
        voidable: boolean;
        shift: boolean;
    };
    voidReasons: string[];
    approvers: Approver[];
};

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section aria-label={title} className="rounded-lg border bg-card p-4 md:p-5">
            <h2 className="text-title-section mb-2">{title}</h2>
            {children}
        </section>
    );
}

function Figure({ label, children, strong = false }: { label: string; children: ReactNode; strong?: boolean }) {
    return (
        <div className={cn('flex items-baseline justify-between gap-4 py-1.5 text-sm', strong && 'font-semibold')}>
            <dt className={strong ? '' : 'text-muted-foreground'}>{label}</dt>
            <dd className="tabular text-right">{children}</dd>
        </div>
    );
}

/** A print button that loads a print view in a hidden iframe and offers "Buka struk" when it cannot (PR-03, RC-05). */
function PrintButton({
    url,
    action,
    children,
    variant = 'outline',
}: {
    url: string;
    action: 'SALE-REPRINT' | 'SALE-RETURN-RECEIPT';
    children: ReactNode;
    variant?: 'outline' | 'default';
}) {
    const [working, setWorking] = useState(false);
    const [failed, setFailed] = useState(false);

    const run = async () => {
        if (working) return;
        setWorking(true);
        setFailed((await printUrl(withPaperWidth(url))) === 'failed');
        setWorking(false);
    };

    return (
        <>
            <Button type="button" variant={variant} data-action={action} onClick={() => void run()}>
                {working ? <Spinner /> : <Printer aria-hidden />}
                {children}
            </Button>
            {failed && (
                <p role="alert" className="basis-full text-sm text-destructive">
                    Struk belum tercetak.{' '}
                    <a
                        href={withPaperWidth(url)}
                        target="_blank"
                        rel="noreferrer"
                        data-action={action}
                        className="inline-flex min-h-11 min-w-11 items-center font-medium underline underline-offset-4 md:min-h-0 md:min-w-0"
                    >
                        Buka struk
                    </a>
                </p>
            )}
        </>
    );
}

/** SCR-SALE, Detail transaksi (W-15): lines, payments and returns, with Cetak ulang, Retur and Batalkan transaksi by permission. */
export default function SaleShow({ sale, can: allowed, approvers }: Props) {
    const can = useCan();
    const [voiding, setVoiding] = useState(false);
    const completed = sale.status === 'COMPLETED';
    const cashOut = sale.payments.filter((p) => p.kind === 'cash').reduce((sum, p) => sum + p.amount, 0);

    // SALE-VOID precondition: otherwise the note says why and points to Retur.
    let voidNote: string | null = null;
    if (allowed.void && !allowed.voidable) {
        voidNote =
            sale.returns.length > 0
                ? 'Transaksi ini tidak bisa dibatalkan: sudah ada retur. Gunakan Retur.'
                : sale.shiftStatus === 'COUNTED'
                  ? 'Transaksi ini tidak bisa dibatalkan: shift transaksi ini sedang ditutup. Gunakan Retur.'
                  : 'Shift transaksi ini sudah ditutup. Gunakan Retur.';
    }

    return (
        <PageBody width="reading">
            <Head title={`Transaksi ${sale.number}`} />
            <PageHeader
                title={sale.number}
                context={
                    <span className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <Badge
                            className={cn(
                                'border-transparent',
                                completed ? 'bg-success-tint text-success' : 'bg-muted text-muted-foreground',
                            )}
                        >
                            {SALE_STATUS_LABEL[sale.status]}
                        </Badge>
                        <span>
                            {sale.at ? formatDateTime(sale.at) : ''}
                            {sale.cashier ? ` · Kasir ${sale.cashier}` : ''}
                        </span>
                    </span>
                }
                actions={
                    <Button asChild variant="outline">
                        <Link href={salesIndex.url()} data-action="SALE-BACK">
                            Kembali
                        </Link>
                    </Button>
                }
            />

            {(allowed.reprint || allowed.return || allowed.void || allowed.returnNeedsShift) && (
                <div className="mb-4 flex flex-wrap items-center gap-2">
                    {allowed.reprint && (
                        <PrintButton
                            url={receipt.url({ number: sale.number }, { query: { copy: '1' } })}
                            action="SALE-REPRINT"
                        >
                            Cetak ulang
                        </PrintButton>
                    )}
                    {allowed.return &&
                        (allowed.returnNeedsShift ? (
                            <Button
                                type="button"
                                variant="outline"
                                disabled
                                aria-describedby="sale-return-shift-reason"
                                data-action="SALE-RETURN"
                            >
                                Retur
                            </Button>
                        ) : (
                            <Button asChild variant="outline">
                                <Link href={returnCreate.url({ number: sale.number })} data-action="SALE-RETURN">
                                    Retur
                                </Link>
                            </Button>
                        ))}
                    {allowed.void && allowed.voidable && (
                        <Button
                            type="button"
                            variant="outline"
                            data-action="SALE-VOID"
                            onClick={() => setVoiding(true)}
                            className="text-destructive"
                        >
                            Batalkan transaksi
                        </Button>
                    )}
                    {allowed.return && allowed.returnNeedsShift && (
                        <p
                            id="sale-return-shift-reason"
                            role="status"
                            className="basis-full text-sm text-muted-foreground"
                        >
                            Buka shift dulu untuk mengembalikan uang.{' '}
                            <Link
                                href={posIndex.url({ query: { return_to: returnCreate.url({ number: sale.number }) } })}
                                data-action="SHELL-NAV-POS"
                                className="font-medium text-primary underline underline-offset-4"
                            >
                                Buka shift
                            </Link>
                        </p>
                    )}
                    {voidNote && (
                        <p role="status" className="basis-full text-sm text-muted-foreground">
                            {voidNote}
                        </p>
                    )}
                </div>
            )}

            {sale.status === 'VOIDED' && (
                <div role="status" className="mb-4 rounded-lg border bg-muted p-4 text-sm">
                    <p className="font-medium">
                        Dibatalkan{sale.voidedAt ? ` pada ${formatDateTime(sale.voidedAt)}` : ''}
                    </p>
                    <p className="mt-1 text-muted-foreground">
                        Alasan: {voidReasonLabel(sale.voidReason)}
                        {sale.voidNote ? ` · ${sale.voidNote}` : ''}
                    </p>
                </div>
            )}

            <div className="grid gap-4 lg:grid-cols-2">
                <Section title="Barang">
                    <ul className="divide-y" data-testid="sale-lines">
                        {sale.lines.map((l) => (
                            <li key={l.id} className="flex items-start justify-between gap-4 py-2 text-sm">
                                <span className="min-w-0">
                                    <span className="block font-medium break-words">{l.name}</span>
                                    <span className="tabular block text-xs text-muted-foreground">
                                        {formatQty(l.qtyMilli)} {l.unit} × {formatMoney(l.price)}
                                    </span>
                                    {l.returnedMilli > 0 && (
                                        <span className="tabular block text-xs text-muted-foreground">
                                            Diretur {formatQty(l.returnedMilli)} {l.unit}
                                        </span>
                                    )}
                                </span>
                                <span className="tabular shrink-0">{formatMoney(l.gross)}</span>
                            </li>
                        ))}
                    </ul>
                </Section>

                <div className="grid content-start gap-4">
                    <Section title="Pembayaran">
                        <dl className="divide-y">
                            <Figure label="Subtotal">{formatMoney(sale.subtotal)}</Figure>
                            {sale.discount > 0 && (
                                <Figure
                                    label={
                                        sale.discountApprover ? `Diskon (disetujui ${sale.discountApprover})` : 'Diskon'
                                    }
                                >
                                    <span data-testid="sale-discount">-{formatMoney(sale.discount)}</span>
                                </Figure>
                            )}
                            <Figure label="Total" strong>
                                <span data-testid="sale-total">{formatMoney(sale.total)}</span>
                            </Figure>
                            {sale.payments.map((p, i) => (
                                <Figure key={i} label={p.reference ? `${p.method} (${p.reference})` : p.method}>
                                    {formatMoney(p.amount)}
                                </Figure>
                            ))}
                            {sale.tendered !== null && (
                                <>
                                    <Figure label="Uang diterima">{formatMoney(sale.tendered)}</Figure>
                                    <Figure label="Kembalian">{formatMoney(sale.change)}</Figure>
                                </>
                            )}
                        </dl>
                        {can('shift.own|shift.manage') && allowed.shift && (
                            <p className="mt-3 text-sm">
                                <Link
                                    href={shiftShow.url({ shift: sale.shiftId })}
                                    data-action="SALE-SHIFT"
                                    className="inline-flex min-h-11 min-w-11 items-center font-medium underline underline-offset-4 md:min-h-0 md:min-w-0"
                                >
                                    Shift {sale.shiftId}
                                </Link>
                            </p>
                        )}
                    </Section>

                    {sale.returns.length > 0 && (
                        <Section title="Retur">
                            <ul className="divide-y" data-testid="sale-returns">
                                {sale.returns.map((r) => (
                                    <li key={r.number} className="grid gap-2 py-2 text-sm">
                                        <span className="flex items-start justify-between gap-4">
                                            <span className="min-w-0">
                                                <span className="tabular block font-medium">{r.number}</span>
                                                <span className="block text-xs text-muted-foreground">
                                                    {formatDateTime(r.at)} · {r.user}
                                                </span>
                                                <span className="block text-xs text-muted-foreground">
                                                    {returnReasonLabel(r.reason)} · {r.method}
                                                </span>
                                            </span>
                                            <span className="tabular shrink-0">{formatMoney(r.refund)}</span>
                                        </span>
                                        <span className="flex flex-wrap gap-2">
                                            <PrintButton
                                                url={returnReceipt.url({ number: r.number })}
                                                action="SALE-RETURN-RECEIPT"
                                            >
                                                Struk retur {r.number}
                                            </PrintButton>
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </Section>
                    )}
                </div>
            </div>

            {voiding && (
                <VoidDialog
                    number={sale.number}
                    saleId={sale.id}
                    total={sale.total}
                    cashOut={cashOut}
                    needsApproval={!can('sales.void')}
                    approvers={approvers}
                    onClose={() => setVoiding(false)}
                />
            )}
        </PageBody>
    );
}

SaleShow.layout = { title: 'Transaksi' };
