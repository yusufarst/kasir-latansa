import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { Field, focusFirstError } from '@/components/app/field';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { MoneyInput } from '@/components/pos/money-input';
import { useShiftCommit } from '@/components/shifts/use-shift-commit';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import type { CommitOutcome } from '@/lib/commit';
import { formatMoney } from '@/lib/format';
import type { HttpError } from '@/lib/http';
import { type CashDirection, type CashReason, OPEN_CASH_EVENT, reasonsFor } from '@/lib/shift';
import { cn } from '@/lib/utils';
import { store } from '@/routes/shifts/cash-movements';

// The reply carries no expected cash (blind count, BR-09): only whether the drawer would now be short.
type Reply = { cash_movement_id: number; drawer_negative: boolean; replayed?: boolean };
type Body = { direction: CashDirection; amount: number; reason: CashReason; note: string | null } & Record<
    string,
    unknown
>;

/**
 * SCR-CASHMOVE host: lives once in the shell, so the chip menu of every screen and the close screen open the
 * same dialog (SHELL-CASH-IN, SHELL-CASH-OUT). It serves the user's own OPEN shift only.
 */
export function CashMovementHost({ shiftId }: { shiftId: number | null }) {
    const [direction, setDirection] = useState<CashDirection | null>(null);
    const [key, setKey] = useState(0);

    useEffect(() => {
        const open = (e: Event) => {
            setDirection((e as CustomEvent<CashDirection>).detail);
            setKey((k) => k + 1);
        };
        window.addEventListener(OPEN_CASH_EVENT, open);
        return () => window.removeEventListener(OPEN_CASH_EVENT, open);
    }, []);

    if (shiftId === null || direction === null) return null;
    return <CashMovementDialog key={key} shiftId={shiftId} direction={direction} onClose={() => setDirection(null)} />;
}

function CashMovementDialog({
    shiftId,
    direction,
    onClose,
}: {
    shiftId: number;
    direction: CashDirection;
    onClose: () => void;
}) {
    const online = useOnline();
    const reasons = reasonsFor(direction);
    const commit = useShiftCommit<Body, Reply>(() => store.url({ shift: shiftId }));
    const [amount, setAmount] = useState<number | null>(null);
    const [reason, setReason] = useState<CashReason | null>(null);
    const [note, setNote] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<{ tone: 'info' | 'error'; text: string } | null>(null);
    const body = useRef<HTMLDivElement>(null);

    const word = direction === 'in' ? 'masuk' : 'keluar';
    const busy = commit.busy;
    const working = commit.state === 'sending' || commit.state === 'checking';
    // After an unconfirmed attempt the same key is sent again, so the entry must not change.
    const [pending, setPending] = useState(false);

    const needsNote = reason === 'lainnya';
    let blocked: string | null = null;
    if (amount === null || amount < 1) blocked = 'Isi jumlah lebih dari Rp0.';
    else if (reason === null) blocked = 'Pilih alasan.';
    else if (needsNote && note.trim() === '') blocked = 'Tulis keterangan untuk alasan Lainnya.';
    else if (!online) blocked = 'Menunggu koneksi';

    const finish = (out: CommitOutcome<Reply>, sent: number) => {
        switch (out.kind) {
            case 'success': {
                toast.success(`Kas ${word} ${formatMoney(sent)} tercatat.`);
                // CASH-SUBMIT: a cash out above the expected cash is a warning, never a block.
                if (direction === 'out' && out.result.drawer_negative)
                    toast.warning(
                        'Kas keluar lebih besar dari uang yang seharusnya ada di laci. Periksa lagi hitungannya.',
                    );
                onClose();
                if (window.location.pathname.startsWith('/shifts')) router.reload();
                return;
            }
            case 'not-recorded':
                setPending(true);
                setNotice({
                    tone: 'info',
                    text: 'Belum bisa memastikan kas tercatat. Pilih Simpan lagi; data yang sama tidak akan tercatat dua kali.',
                });
                return;
            case 'rejected': {
                setPending(false);
                const e = out.error as HttpError;
                if (e.code === 'VALIDATION') {
                    const fields: Record<string, string> = {};
                    for (const [k, v] of Object.entries(e.body?.fields ?? {}))
                        fields[k] = String(Array.isArray(v) ? v[0] : v);
                    setErrors(fields);
                    setNotice(null);
                    focusFirstError(body.current);
                    return;
                }
                setNotice({ tone: 'error', text: e.message });
                if (e.code === 'SHIFT_NOT_OPEN' || e.code === 'SHIFT_COUNTED') router.reload();
                return;
            }
            default:
                return;
        }
    };

    const submit = async () => {
        if (busy || blocked !== null || amount === null || reason === null) return;
        setErrors({});
        setNotice(null);
        const trimmed = note.trim();
        finish(await commit.submit({ direction, amount, reason, note: trimmed === '' ? null : trimmed }), amount);
    };

    const footer = (
        <>
            <Button type="button" variant="outline" size="lg" data-action="CASH-BACK" disabled={busy} onClick={onClose}>
                Kembali
            </Button>
            <Button
                type="button"
                size="lg"
                data-action="CASH-SUBMIT"
                disabled={busy || blocked !== null}
                onClick={() => void submit()}
                className="w-full md:w-auto"
            >
                {working && <Spinner />}
                {working ? 'Menyimpan…' : pending ? 'Simpan lagi' : 'Simpan'}
            </Button>
        </>
    );

    return (
        <ResponsiveDialog
            open
            onOpenChange={(next) => !next && onClose()}
            title={`Kas ${word}`}
            description={
                direction === 'in'
                    ? 'Catat uang yang kamu masukkan ke laci shift ini.'
                    : 'Catat uang yang kamu ambil dari laci shift ini.'
            }
            busy={busy}
            footer={footer}
        >
            <div ref={body} className="grid gap-4 pt-1">
                {commit.state === 'checking' && (
                    <Alert role="status" className="border-warning/40 bg-warning-tint">
                        <span className="col-start-2">Koneksi terputus. Memeriksa apakah sudah tercatat…</span>
                    </Alert>
                )}
                {commit.state === 'idle' && notice && (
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

                <Field label="Jumlah" error={errors.amount}>
                    <MoneyInput
                        name="amount"
                        data-action="CASH-SUBMIT"
                        amount={amount}
                        onAmount={setAmount}
                        disabled={busy || pending}
                        maxLength={13}
                        autoFocus
                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                    />
                </Field>

                <div role="radiogroup" aria-label="Alasan" className="grid gap-2">
                    <span className="text-sm font-medium">Alasan</span>
                    <div className="flex flex-wrap gap-2">
                        {reasons.map((r) => (
                            <button
                                key={r.value}
                                type="button"
                                role="radio"
                                aria-checked={r.value === reason}
                                data-action="CASH-SUBMIT"
                                disabled={busy || pending}
                                onClick={() => setReason(r.value)}
                                className={cn(
                                    'inline-flex min-h-11 items-center rounded-full border px-4 text-sm font-medium transition-[background-color,border-color,color] duration-[var(--dur-fast)] disabled:opacity-50 md:min-h-9',
                                    r.value === reason
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'border-input bg-background [@media(hover:hover)]:enabled:hover:bg-accent',
                                )}
                            >
                                {r.label}
                            </button>
                        ))}
                    </div>
                    {errors.reason && (
                        <p role="alert" className="text-sm text-destructive">
                            {errors.reason}
                        </p>
                    )}
                </div>

                <Field label={needsNote ? 'Keterangan' : 'Keterangan (opsional)'} error={errors.note}>
                    <Input
                        name="note"
                        data-action="CASH-SUBMIT"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        disabled={busy || pending}
                        maxLength={200}
                        autoComplete="off"
                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                    />
                </Field>

                {blocked && !busy && <p className="text-sm text-muted-foreground">{blocked}</p>}
            </div>
        </ResponsiveDialog>
    );
}
