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
import { cn } from '@/lib/utils';

export type PaymentMethod = { id: number; name: string; kind: 'cash' | 'noncash'; requiresReference: boolean };

export type CheckoutPayment =
    { payment_method_id: number; tendered: number } | { payment_method_id: number; amount: number; reference?: string };

type Props = {
    open: boolean;
    onClose: () => void;
    total: number;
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

/**
 * SCR-POS-PAY (W-03): cash with quick cash, or one non-cash method. Split payments are not part of this slice.
 * The primary button is the commit (CS-07, CS-08); it never commits on Enter inside the fields (CS-01).
 */
export function PayDialog({
    open,
    onClose,
    total,
    methods,
    state,
    notice,
    fieldErrors,
    scanIgnored,
    onSubmit,
    onRecheck,
}: Props) {
    const cashMethod = methods.find((m) => m.kind === 'cash') ?? null;
    const [methodId, setMethodId] = useState<number | null>(cashMethod?.id ?? methods[0]?.id ?? null);
    const [tendered, setTendered] = useState<number | null>(null);
    const [reference, setReference] = useState('');
    const online = useOnline();

    const method = methods.find((m) => m.id === methodId) ?? null;
    const busy = state !== 'idle';
    const working = state === 'sending' || state === 'checking';
    const chips = useMemo(() => quickCash(total), [total]);

    const isCash = method?.kind === 'cash';
    const received = tendered ?? 0;
    const change = isCash ? received - total : 0;
    const missingRef = !isCash && method?.requiresReference === true && reference.trim() === '';

    let reason: string | null = null;
    if (method === null) reason = 'Belum ada metode pembayaran aktif.';
    else if (isCash && received < total) reason = `Uang kurang ${formatMoney(total - received)}`;
    else if (missingRef) reason = 'Isi nomor referensi pembayaran.';
    else if (!online) reason = 'Menunggu koneksi';

    const submit = () => {
        if (busy || reason !== null || method === null) return;
        if (isCash) onSubmit([{ payment_method_id: method.id, tendered: received }]);
        else {
            const ref = reference.trim();
            onSubmit([{ payment_method_id: method.id, amount: total, ...(ref ? { reference: ref } : {}) }]);
        }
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

                <div role="radiogroup" aria-label="Metode pembayaran" className="flex flex-wrap gap-2">
                    {methods.map((m) => (
                        <button
                            key={m.id}
                            type="button"
                            role="radio"
                            aria-checked={m.id === methodId}
                            data-action="PAY-METHOD"
                            disabled={busy}
                            onClick={() => {
                                setMethodId(m.id);
                                setReference('');
                            }}
                            className={cn(
                                'inline-flex min-h-11 items-center rounded-full border px-4 text-sm font-medium transition-[background-color,border-color,color] duration-[var(--dur-fast)] disabled:opacity-50 md:min-h-9',
                                m.id === methodId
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
                        <Field label="Uang diterima" error={fieldErrors['payments.0.tendered']}>
                            <MoneyInput
                                name="tendered"
                                data-action="PAY-SUBMIT"
                                amount={tendered}
                                onAmount={setTendered}
                                disabled={busy}
                                maxLength={13}
                            />
                        </Field>
                        <div className="flex flex-wrap gap-2" role="group" aria-label="Nominal cepat">
                            <Button
                                type="button"
                                variant="outline"
                                data-action="PAY-QUICK"
                                disabled={busy}
                                onClick={() => setTendered(total)}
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
                                    onClick={() => setTendered(c)}
                                    className="tabular"
                                >
                                    {new Intl.NumberFormat('id-ID').format(c)}
                                </Button>
                            ))}
                        </div>
                        <div aria-live="polite" className="flex items-baseline justify-between gap-3">
                            <span className="text-sm text-muted-foreground">Kembalian</span>
                            <span className="text-figure tabular" data-testid="pay-change">
                                {formatMoney(Math.max(0, change))}
                            </span>
                        </div>
                    </>
                ) : (
                    method && (
                        <>
                            <div className="flex items-baseline justify-between gap-3">
                                <span className="text-sm text-muted-foreground">Dibayar lewat {method.name}</span>
                                <span className="text-figure tabular">{formatMoney(total)}</span>
                            </div>
                            <Field
                                label={method.requiresReference ? 'Nomor referensi' : 'Nomor referensi (opsional)'}
                                error={fieldErrors['payments.0.reference']}
                            >
                                <Input
                                    name="reference"
                                    data-action="PAY-SUBMIT"
                                    value={reference}
                                    onChange={(e) => setReference(e.target.value)}
                                    disabled={busy}
                                    maxLength={60}
                                    autoComplete="off"
                                />
                            </Field>
                        </>
                    )
                )}
                {fieldErrors['payments.0.amount'] && (
                    <p role="alert" className="text-sm text-destructive">
                        {fieldErrors['payments.0.amount']}
                    </p>
                )}
                {reason && !busy && <p className="text-sm text-muted-foreground">{reason}</p>}
            </div>
        </ResponsiveDialog>
    );
}
