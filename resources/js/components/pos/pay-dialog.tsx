import { Plus } from 'lucide-react';
import { useMemo, useState } from 'react';

import { Field } from '@/components/app/field';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { MoneyInput } from '@/components/pos/money-input';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { quickCash } from '@/lib/cash';
import type { CommitState } from '@/lib/commit';
import { formatMoney } from '@/lib/format';
import {
    addRow,
    canAddRow,
    cashRowOf,
    type CheckoutPayment,
    initialRows,
    type PayRow,
    type PaymentMethod,
    removeRow,
    type Settlement,
    setRowMethod,
    settle,
    toPayments,
} from '@/lib/payment';
import { cn } from '@/lib/utils';

export type { CheckoutPayment, PaymentMethod } from '@/lib/payment';

type Props = {
    open: boolean;
    onClose: () => void;
    /** The grand total: subtotal minus the discount (BR-06). */
    total: number;
    /** The discount already taken off, shown under the total. */
    discount: number;
    methods: PaymentMethod[];
    state: CommitState;
    /** RC-01/RC-02 text under the title: unknown outcome, not recorded, a rejection. */
    notice: { tone: 'info' | 'error'; text: string } | null;
    /** Field messages from a 422, keyed like `payments.0.tendered`. */
    fieldErrors: Record<string, string>;
    /** IS-15: a scan was ignored while this dialog is open. */
    scanIgnored: boolean;
    onSubmit: (payments: CheckoutPayment[]) => void;
    onRecheck: () => void;
};

/** Server messages that belong to no single row: the payments as a whole, the discount, the lines. */
const GENERAL_ERRORS = ['payments', 'discount.value', 'discount.type', 'lines'];

/**
 * SCR-POS-PAY (W-03): cash with quick cash, or one non-cash method; "+ Tambah metode lain" splits the total over
 * rows (BR-07: at most one cash row, non-cash never above what is due, "Sisa tagihan" down to Rp 0). The rows and
 * their rules live in lib/payment.ts; the server decides. The primary button is the commit (CS-07, CS-08); it never
 * commits on Enter inside the fields (CS-01).
 */
export function PayDialog({
    open,
    onClose,
    total,
    discount,
    methods,
    state,
    notice,
    fieldErrors,
    scanIgnored,
    onSubmit,
    onRecheck,
}: Props) {
    const [rows, setRows] = useState<PayRow[]>(() => initialRows(total, methods));
    const online = useOnline();

    const busy = state !== 'idle';
    const working = state === 'sending' || state === 'checking';
    const split = rows.length > 1;
    const settlement = useMemo(() => settle(total, rows, methods), [total, rows, methods]);
    const reason = settlement.reason ?? (!online ? 'Menunggu koneksi' : null);
    const canAdd = canAddRow(total, rows, methods);
    const cashRow = cashRowOf(rows, methods);

    const patch = (key: number, change: Partial<PayRow>) =>
        setRows((current) => current.map((r) => (r.key === key ? { ...r, ...change } : r)));

    const submit = () => {
        if (busy || reason !== null) return;
        onSubmit(toPayments(rows, methods));
    };

    const footer = (
        <>
            <Button type="button" variant="outline" size="lg" data-action="PAY-BACK" disabled={busy} onClick={onClose}>
                Kembali
            </Button>
            <Button
                type="button"
                size="lg"
                data-action="PAY-SUBMIT"
                disabled={busy || reason !== null}
                onClick={submit}
                className="w-full md:w-auto"
            >
                {working && <Spinner />}
                {working ? 'Memproses…' : 'Selesaikan pembayaran'}
            </Button>
        </>
    );

    return (
        <ResponsiveDialog
            open={open}
            onOpenChange={(next) => !next && onClose()}
            title="Pembayaran"
            description="Pilih metode dan selesaikan pembayaran."
            busy={busy}
            footer={footer}
        >
            <div className="grid gap-4 pt-1">
                <div>
                    <p className="text-sm text-muted-foreground">Total tagihan</p>
                    <p className="text-figure-xl tabular" data-testid="pay-total">
                        {formatMoney(total)}
                    </p>
                    {discount > 0 && (
                        <p className="tabular text-caption text-muted-foreground" data-testid="pay-discount">
                            Sudah dipotong diskon {formatMoney(discount)}
                        </p>
                    )}
                </div>

                {state === 'checking' && (
                    <Alert role="status" className="border-warning/40 bg-warning-tint">
                        <span className="col-start-2">Koneksi terputus. Memeriksa apakah sudah tercatat…</span>
                    </Alert>
                )}
                {state === 'locked' && (
                    <Alert role="alert" className="border-warning/40 bg-warning-tint">
                        <div className="col-start-2 grid gap-2">
                            <span>Belum bisa memastikan transaksi tercatat. Layar dikunci supaya tidak dobel.</span>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-action="POS-PENDING-RECHECK"
                                onClick={onRecheck}
                            >
                                Periksa lagi
                            </Button>
                        </div>
                    </Alert>
                )}
                {state === 'idle' && notice && (
                    <p
                        role={notice.tone === 'error' ? 'alert' : 'status'}
                        className={cn(
                            'text-sm',
                            notice.tone === 'error' ? 'text-destructive' : 'text-muted-foreground',
                        )}
                    >
                        {notice.text}
                    </p>
                )}
                {scanIgnored && (
                    <p role="status" className="text-sm text-warning">
                        Scan diabaikan. Selesaikan atau tutup jendela ini dulu.
                    </p>
                )}

                {rows.map((row, index) => (
                    <PayRowView
                        key={row.key}
                        row={row}
                        index={index}
                        split={split}
                        methods={methods}
                        otherCash={cashRow !== null && cashRow.key !== row.key}
                        settlement={settlement}
                        busy={busy}
                        fieldErrors={fieldErrors}
                        onPatch={(change) => patch(row.key, change)}
                        onMethod={(method) =>
                            setRows((current) => setRowMethod(total, current, row.key, method, methods))
                        }
                        onRemove={() => setRows((current) => removeRow(total, current, row.key, methods))}
                    />
                ))}

                {split && (
                    <div aria-live="polite" className="flex items-baseline justify-between gap-3">
                        <span className="text-sm text-muted-foreground">Sisa tagihan</span>
                        <span className="text-figure tabular" data-testid="pay-remaining">
                            {formatMoney(settlement.outstanding)}
                        </span>
                    </div>
                )}

                {rows.length > 0 && (
                    <div className="grid justify-items-start gap-1">
                        <Button
                            type="button"
                            variant="outline"
                            data-action="PAY-ADD-METHOD"
                            disabled={busy || !canAdd}
                            onClick={() => setRows((current) => addRow(total, current, methods))}
                        >
                            <Plus aria-hidden />
                            Tambah metode lain
                        </Button>
                        {!canAdd && !busy && settlement.due <= 0 && (
                            <p className="text-caption text-muted-foreground">Tidak ada sisa tagihan.</p>
                        )}
                    </div>
                )}

                {GENERAL_ERRORS.filter((k) => fieldErrors[k]).map((k) => (
                    <p key={k} role="alert" className="text-sm text-destructive">
                        {fieldErrors[k]}
                    </p>
                ))}
                {reason && !busy && <p className="text-sm text-muted-foreground">{reason}</p>}
            </div>
        </ResponsiveDialog>
    );
}

/** One payment row: its method chips, then the cash fields or the amount and reference of a non-cash method. */
function PayRowView({
    row,
    index,
    split,
    methods,
    otherCash,
    settlement,
    busy,
    fieldErrors,
    onPatch,
    onMethod,
    onRemove,
}: {
    row: PayRow;
    index: number;
    split: boolean;
    methods: PaymentMethod[];
    /** Another row already takes the cash, so this one cannot (BR-07: at most one cash row). */
    otherCash: boolean;
    settlement: Settlement;
    busy: boolean;
    fieldErrors: Record<string, string>;
    onPatch: (change: Partial<PayRow>) => void;
    onMethod: (method: PaymentMethod) => void;
    onRemove: () => void;
}) {
    const method = methods.find((m) => m.id === row.methodId) ?? null;
    const isCash = method?.kind === 'cash';
    const at = (field: string) => fieldErrors[`payments.${index}.${field}`];
    const due = Math.max(0, settlement.due);
    const chips = useMemo(() => quickCash(due), [due]);
    const number = index + 1;

    return (
        <div
            role={split ? 'group' : undefined}
            aria-label={split ? `Pembayaran ${number}` : undefined}
            className={cn('grid gap-4', split && 'gap-3 rounded-lg border p-3')}
        >
            {split && (
                <div className="flex items-center justify-between gap-2">
                    <span className="text-sm font-semibold">Pembayaran {number}</span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        data-action="PAY-REMOVE-METHOD"
                        aria-label={`Hapus metode pembayaran ${number}`}
                        disabled={busy}
                        onClick={onRemove}
                    >
                        Hapus metode
                    </Button>
                </div>
            )}

            <div
                role="radiogroup"
                aria-label={split ? `Metode pembayaran ${number}` : 'Metode pembayaran'}
                className="flex flex-wrap gap-2"
            >
                {methods
                    .filter((m) => m.kind !== 'cash' || !otherCash)
                    .map((m) => (
                        <button
                            key={m.id}
                            type="button"
                            role="radio"
                            aria-checked={m.id === row.methodId}
                            data-action="PAY-METHOD"
                            disabled={busy}
                            onClick={() => m.id !== row.methodId && onMethod(m)}
                            className={cn(
                                'inline-flex min-h-11 items-center rounded-full border px-4 text-sm font-medium transition-[background-color,border-color,color] duration-[var(--dur-fast)] disabled:opacity-50 md:min-h-9',
                                m.id === row.methodId
                                    ? 'border-primary bg-primary text-primary-foreground'
                                    : 'border-input bg-background [@media(hover:hover)]:enabled:hover:bg-accent',
                            )}
                        >
                            {m.name}
                        </button>
                    ))}
            </div>

            {isCash ? (
                <>
                    {split && (
                        <div className="flex items-baseline justify-between gap-3">
                            <span className="text-sm text-muted-foreground">Tagihan tunai</span>
                            <span className="text-figure tabular" data-testid="pay-cash-due">
                                {formatMoney(due)}
                            </span>
                        </div>
                    )}
                    <Field label="Uang diterima" error={at('tendered')}>
                        <MoneyInput
                            name={split ? `tendered-${number}` : 'tendered'}
                            data-action="PAY-SUBMIT"
                            amount={row.tendered}
                            onAmount={(tendered) => onPatch({ tendered })}
                            disabled={busy}
                            maxLength={13}
                        />
                    </Field>
                    <div className="flex flex-wrap gap-2" role="group" aria-label="Nominal cepat">
                        <Button
                            type="button"
                            variant="outline"
                            data-action="PAY-QUICK"
                            disabled={busy || due <= 0}
                            onClick={() => onPatch({ tendered: due })}
                        >
                            Uang pas
                        </Button>
                        {chips.map((c) => (
                            <Button
                                key={c}
                                type="button"
                                variant="outline"
                                data-action="PAY-QUICK"
                                disabled={busy}
                                onClick={() => onPatch({ tendered: c })}
                                className="tabular"
                            >
                                {new Intl.NumberFormat('id-ID').format(c)}
                            </Button>
                        ))}
                    </div>
                    <div aria-live="polite" className="flex items-baseline justify-between gap-3">
                        <span className="text-sm text-muted-foreground">Kembalian</span>
                        <span className="text-figure tabular" data-testid="pay-change">
                            {formatMoney(settlement.change)}
                        </span>
                    </div>
                </>
            ) : (
                method && (
                    <>
                        <Field label="Jumlah" error={at('amount') ?? settlement.rowErrors[row.key]}>
                            <MoneyInput
                                name={split ? `amount-${number}` : 'amount'}
                                data-action="PAY-SUBMIT"
                                amount={row.amount}
                                onAmount={(amount) => onPatch({ amount })}
                                disabled={busy}
                                maxLength={13}
                            />
                        </Field>
                        <Field
                            label={method.requiresReference ? 'Nomor referensi' : 'Nomor referensi (opsional)'}
                            error={at('reference')}
                        >
                            <Input
                                name={split ? `reference-${number}` : 'reference'}
                                data-action="PAY-SUBMIT"
                                value={row.reference}
                                onChange={(e) => onPatch({ reference: e.target.value })}
                                disabled={busy}
                                maxLength={60}
                                autoComplete="off"
                            />
                        </Field>
                    </>
                )
            )}
        </div>
    );
}
