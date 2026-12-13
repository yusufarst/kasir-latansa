import { Head, Link, router } from '@inertiajs/react';
import { Check, CircleCheck, Printer } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

import { ActionBar } from '@/components/app/action-bar';
import { Field, focusFirstError } from '@/components/app/field';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { type Approver, ApprovalDialog, bindsSignature } from '@/components/approvals/approval-dialog';
import { ChoiceChips } from '@/components/sales/choice-chips';
import { useShiftCommit } from '@/components/shifts/use-shift-commit';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import type { CommitOutcome } from '@/lib/commit';
import { formatMoney, formatQty, formatQtyUnit } from '@/lib/format';
import type { HttpError } from '@/lib/http';
import { useCan } from '@/lib/permissions';
import { withPaperWidth } from '@/lib/device';
import { printUrl } from '@/lib/print';
import { parseQty, qtyToInput } from '@/lib/qty';
import {
    defaultRestock,
    RETURN_REASONS,
    type ReturnReason,
    returnableMilli,
    returnAmount,
    type SaleStatus,
} from '@/lib/sales';
import { cn } from '@/lib/utils';
import { show as saleShow } from '@/routes/sales';
import { store } from '@/routes/sales/returns';
import { receipt as returnReceipt } from '@/routes/returns';

type Line = {
    id: number;
    name: string;
    unit: string;
    trackStock: boolean;
    qtyMilli: number;
    returnedMilli: number;
    price: number;
    amount: number;
    returnedAmount: number;
    allowsDecimal: boolean;
};

type Props = {
    sale: { id: number; number: string; status: SaleStatus; total: number; lines: Line[] };
    reasons: string[];
    refundMethods: { id: number; name: string; kind: 'cash' | 'noncash' }[];
    defaultRefundMethod: number | null;
    shiftOpen: boolean;
    approvers: Approver[];
};

type Reply = { return_id: number; number: string; refund_amount: number; refund_kind: string; refund_method: string };
type Body = {
    lines: { sale_line_id: number; qty_milli: number; restock: boolean }[];
    reason: ReturnReason;
    note: string | null;
    refund_method_id: number;
    approval_token: string | null;
};

/** The quantity typed for a line: whole milli, 0 when empty, null when it cannot be read. */
function typedMilli(text: string, line: Line): number | null {
    if (text.trim() === '') return 0;
    return parseQty(text, line.allowsDecimal);
}

/** SCR-RETURN (W-15 flow): lines with quantities, reason, restock and refund method → Simpan retur; a Kasir needs an approver's PIN. */
export default function SaleReturn({ sale, defaultRefundMethod, refundMethods, shiftOpen, approvers }: Props) {
    const can = useCan();
    const online = useOnline();
    const commit = useShiftCommit<Body, Reply>(() => store.url({ number: sale.number }));
    const needsApproval = !can('sales.return');

    const [qtys, setQtys] = useState<Record<number, string>>({});
    const [restockPick, setRestockPick] = useState<Record<number, boolean>>({});
    const [reason, setReason] = useState<ReturnReason | null>(null);
    const [note, setNote] = useState('');
    const [methodId, setMethodId] = useState<number | null>(
        refundMethods.some((m) => m.id === defaultRefundMethod) ? defaultRefundMethod : (refundMethods[0]?.id ?? null),
    );
    const [stage, setStage] = useState<'form' | 'approve'>('form');
    // The token of a Kasir's approval and the content it was given for (GAP-004): it is sent only while unchanged.
    const [approval, setApproval] = useState<{ token: string; bound: string } | null>(null);
    const [askers, setAskers] = useState<Approver[]>(approvers);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<{ tone: 'info' | 'error'; text: string } | null>(null);
    // After an unconfirmed attempt the same key is sent again, so the entry must not change.
    const [pending, setPending] = useState(false);
    const [done, setDone] = useState<Reply | null>(null);
    const [printFailed, setPrintFailed] = useState(false);
    const body = useRef<HTMLDivElement>(null);

    const busy = commit.busy;
    const working = commit.state === 'sending' || commit.state === 'checking';
    const locked = busy || pending;
    const completed = sale.status === 'COMPLETED';
    const anyLeft = sale.lines.some((l) => returnableMilli(l) > 0);

    // Per line: the quantity, its problem (if any) and the refund shown beforehand (BR-12, display only).
    const rows = useMemo(
        () =>
            sale.lines.map((line) => {
                const text = qtys[line.id] ?? '';
                const milli = typedMilli(text, line);
                const left = returnableMilli(line);
                let problem: string | null = null;
                if (milli === null || milli < 0) problem = 'Jumlah tidak valid.';
                else if (milli > left)
                    problem = `Jumlah retur melebihi sisa yang bisa diretur (${formatQtyUnit(left, line.unit)}).`;
                const qty = milli !== null && problem === null ? milli : 0;
                const restock = restockPick[line.id] ?? defaultRestock(reason, line.trackStock);
                return { line, text, qty, left, problem, restock, amount: returnAmount(line, qty) };
            }),
        [sale.lines, qtys, restockPick, reason],
    );
    const refund = rows.reduce((sum, r) => sum + r.amount, 0);
    const chosen = rows.filter((r) => r.qty > 0);
    const needsNote = reason === 'lainnya';
    const method = refundMethods.find((m) => m.id === methodId) ?? null;
    const bodyLines = chosen.map((r) => ({ sale_line_id: r.line.id, qty_milli: r.qty, restock: r.restock }));
    // The binds of the sales.return approval: the sale, the refund method and exactly these lines.
    const binds = { sale_id: sale.id, refund_method_id: method?.id ?? null, lines: bodyLines };
    const signature = bindsSignature(binds);
    const token = approval !== null && approval.bound === signature ? approval.token : null;

    let blocked: string | null = null;
    if (!shiftOpen) blocked = 'Buka shift dulu untuk mengembalikan uang';
    else if (rows.some((r) => r.problem !== null)) blocked = 'Periksa jumlah retur.';
    else if (chosen.length === 0) blocked = 'Isi jumlah retur minimal satu barang.';
    else if (reason === null) blocked = 'Pilih alasan retur.';
    else if (needsNote && note.trim() === '') blocked = 'Tulis alasan retur.';
    else if (method === null) blocked = 'Pilih metode pengembalian.';
    else if (!online) blocked = 'Menunggu koneksi';

    const setQty = (id: number, text: string) => {
        setQtys((q) => ({ ...q, [id]: text.replace(/[^\d.,]/g, '') }));
        setErrors({});
    };

    const changeReason = (next: ReturnReason) => {
        setReason(next);
        setRestockPick({}); // BR-11: a new reason brings back its default restock
    };

    // RET-ALL: every quantity set to the most that can still be returned.
    const fillMax = () => {
        setQtys(
            Object.fromEntries(
                sale.lines.map((l) => [l.id, returnableMilli(l) > 0 ? qtyToInput(returnableMilli(l)) : '']),
            ),
        );
        setErrors({});
    };

    const finish = (out: CommitOutcome<Reply>) => {
        switch (out.kind) {
            case 'success':
                setDone(out.result);
                setApproval(null);
                setNotice(null);
                toast.success(`Retur ${out.result.number} tersimpan.`);
                return;
            case 'not-recorded':
                setPending(true);
                setNotice({
                    tone: 'info',
                    text: 'Belum tercatat. Pilih Simpan lagi; data yang sama tidak akan tercatat dua kali.',
                });
                return;
            case 'rejected': {
                setPending(false);
                // A refused return never reuses its approval: the next attempt is approved again (GAP-004).
                setApproval(null);
                const e = out.error as HttpError;
                if (e.code === 'APPROVAL_REQUIRED' || e.code === 'APPROVAL_INVALID') {
                    // RC-06: an approval that expired or was never given is requested again.
                    setApproval(null);
                    const given = (e.body?.details as { approvers?: Approver[] } | undefined)?.approvers;
                    if (given) setAskers(given);
                    setNotice({ tone: 'error', text: e.message });
                    setStage('approve');
                    return;
                }
                if (e.code === 'VALIDATION') {
                    const fields: Record<string, string> = {};
                    for (const [k, v] of Object.entries(e.body?.fields ?? {}))
                        fields[k] = String(Array.isArray(v) ? v[0] : v);
                    setErrors(fields);
                    setNotice({ tone: 'error', text: Object.values(fields)[0] ?? e.message });
                    focusFirstError(body.current);
                    return;
                }
                setNotice({ tone: 'error', text: e.message });
                // The page holds the returnable quantities and the shift: ask the server again.
                if (['RETURN_EXCEEDS', 'SHIFT_NOT_OPEN', 'SHIFT_COUNTED', 'DOCUMENT_STATE'].includes(e.code))
                    router.reload({ only: ['sale', 'shiftOpen'] });
                return;
            }
            default:
                return;
        }
    };

    const send = async (approval: string | null) => {
        if (busy || blocked !== null || reason === null || method === null) return;
        setErrors({});
        setNotice(null);
        const trimmed = note.trim();
        finish(
            await commit.submit({
                lines: bodyLines,
                reason,
                note: trimmed === '' ? null : trimmed,
                refund_method_id: method.id,
                approval_token: approval,
            }),
        );
    };

    const submit = () => {
        if (needsApproval && token === null) {
            setNotice(null);
            setStage('approve');
            return;
        }
        void send(token);
    };

    const print = async (number: string) => {
        setPrintFailed((await printUrl(withPaperWidth(returnReceipt.url({ number })))) === 'failed');
    };

    // ---- Result ---------------------------------------------------------------------------------------------------
    if (done) {
        const url = withPaperWidth(returnReceipt.url({ number: done.number }));
        return (
            <PageBody width="task">
                <Head title={`Retur ${sale.number}`} />
                <PageHeader title="Retur" context={sale.number} />
                <section
                    aria-labelledby="return-done"
                    data-result
                    className="grid justify-items-center gap-3 px-4 py-8 text-center md:px-6"
                >
                    <CircleCheck className="size-10 text-success" aria-hidden />
                    <div>
                        <h2 id="return-done" className="text-title-section">
                            Retur tersimpan
                        </h2>
                        <p className="tabular mt-1 text-sm text-muted-foreground" data-testid="return-number">
                            {done.number}
                        </p>
                    </div>
                    <div role="status">
                        <p className="text-sm text-muted-foreground">Uang dikembalikan</p>
                        <p className="text-figure-xl tabular" data-testid="return-refund-done">
                            {formatMoney(done.refund_amount)}
                        </p>
                        <p className="mt-1 text-sm text-muted-foreground">Lewat {done.refund_method}</p>
                    </div>
                    {printFailed && (
                        <p role="alert" className="text-sm text-destructive">
                            Struk belum tercetak.{' '}
                            <a
                                href={url}
                                target="_blank"
                                rel="noreferrer"
                                data-action="RET-PRINT"
                                className="inline-flex min-h-11 items-center font-medium underline underline-offset-4 md:min-h-0"
                            >
                                Buka struk
                            </a>
                        </p>
                    )}
                    <div className="mt-1 grid w-full max-w-xs gap-2">
                        <Button
                            type="button"
                            size="lg"
                            variant="outline"
                            data-action="RET-PRINT"
                            onClick={() => void print(done.number)}
                        >
                            <Printer aria-hidden />
                            Cetak struk retur
                        </Button>
                        <Button asChild size="lg">
                            <Link href={saleShow.url({ number: sale.number })} data-action="RET-BACK">
                                Kembali
                            </Link>
                        </Button>
                    </div>
                </section>
            </PageBody>
        );
    }

    // ---- Nothing to return ----------------------------------------------------------------------------------------
    if (!completed || !anyLeft) {
        return (
            <PageBody width="task">
                <Head title={`Retur ${sale.number}`} />
                <PageHeader
                    title="Retur"
                    context={sale.number}
                    actions={
                        <Button asChild variant="outline">
                            <Link href={saleShow.url({ number: sale.number })} data-action="RET-BACK">
                                Kembali
                            </Link>
                        </Button>
                    }
                />
                <p role="status" className="py-8 text-center text-sm text-muted-foreground">
                    {completed ? 'Semua barang di transaksi ini sudah diretur.' : 'Dokumen ini sudah dibatalkan.'}
                </p>
            </PageBody>
        );
    }

    if (stage === 'approve') {
        return (
            <ApprovalDialog
                action="sales.return"
                binds={binds}
                summary={{
                    rows: [
                        { label: 'Transaksi', value: sale.number },
                        { label: 'Pengembalian', value: formatMoney(refund) },
                        { label: 'Metode', value: method?.name ?? '—' },
                    ],
                    items: chosen.map(
                        (r) =>
                            `${r.line.name} × ${formatQtyUnit(r.qty, r.line.unit)}${r.line.trackStock && !r.restock ? ' (tidak masuk stok)' : ''}`,
                    ),
                }}
                approvers={askers}
                onBack={() => setStage('form')}
                onApproved={(approved) => {
                    setApproval({ token: approved.token, bound: signature });
                    setStage('form');
                    void send(approved.token);
                }}
            />
        );
    }

    const buttonLabel = working ? 'Menyimpan…' : pending ? 'Simpan lagi' : 'Simpan retur';

    return (
        <div className="flex min-h-[calc(100dvh-3.5rem)] flex-col md:min-h-[calc(100dvh-1.25rem)]">
            <Head title={`Retur ${sale.number}`} />
            <PageBody width="reading" className="w-full flex-1">
                <PageHeader
                    title="Retur"
                    context={sale.number}
                    actions={
                        <Button asChild variant="outline">
                            <Link href={saleShow.url({ number: sale.number })} data-action="RET-BACK">
                                Kembali
                            </Link>
                        </Button>
                    }
                />

                <div ref={body} className="grid gap-4">
                    {!shiftOpen && (
                        <Alert role="status" className="border-warning/40 bg-warning-tint">
                            <span className="col-start-2">
                                Buka shift dulu untuk mengembalikan uang. Uang retur keluar dari laci shift Anda.
                            </span>
                        </Alert>
                    )}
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

                    <fieldset disabled={locked} className="contents">
                        <section aria-labelledby="return-lines" className="grid gap-3">
                            <div className="flex items-center justify-between gap-3">
                                <h2 id="return-lines" className="text-title-section">
                                    Barang yang diretur
                                </h2>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    data-action="RET-ALL"
                                    disabled={locked}
                                    onClick={fillMax}
                                >
                                    Retur semua
                                </Button>
                            </div>
                            {errors.lines && (
                                <p role="alert" className="text-sm text-destructive">
                                    {errors.lines}
                                </p>
                            )}
                            <ul className="grid gap-3" aria-labelledby="return-lines">
                                {rows.map((r) => (
                                    <li
                                        key={r.line.id}
                                        data-testid="return-line"
                                        className="rounded-[10px] border bg-card p-3 md:p-4"
                                    >
                                        <div className="flex items-start justify-between gap-3">
                                            <div className="min-w-0">
                                                <p className="text-sm font-medium break-words">{r.line.name}</p>
                                                <p className="tabular text-caption text-muted-foreground">
                                                    Terjual {formatQtyUnit(r.line.qtyMilli, r.line.unit)}
                                                    {r.line.returnedMilli > 0 &&
                                                        ` · sudah diretur ${formatQty(r.line.returnedMilli)}`}
                                                    {' · '}sisa {formatQtyUnit(r.left, r.line.unit)}
                                                </p>
                                            </div>
                                            <p className="tabular shrink-0 text-sm" aria-live="polite">
                                                {r.amount > 0 ? formatMoney(r.amount) : ''}
                                            </p>
                                        </div>
                                        {r.left > 0 ? (
                                            <div className="mt-3 grid gap-3 sm:grid-cols-[minmax(0,9rem)_1fr] sm:items-start">
                                                <Field
                                                    label={
                                                        <>
                                                            Jumlah retur
                                                            <span className="sr-only"> {r.line.name}</span>
                                                        </>
                                                    }
                                                    error={r.problem ?? undefined}
                                                >
                                                    <Input
                                                        inputMode={r.line.allowsDecimal ? 'decimal' : 'numeric'}
                                                        autoComplete="off"
                                                        data-action="RET-SUBMIT"
                                                        placeholder="0"
                                                        value={r.text}
                                                        maxLength={12}
                                                        className="tabular"
                                                        onChange={(e) => setQty(r.line.id, e.target.value)}
                                                    />
                                                </Field>
                                                {r.line.trackStock && r.qty > 0 && (
                                                    <button
                                                        type="button"
                                                        role="checkbox"
                                                        aria-checked={r.restock}
                                                        data-action="RET-SUBMIT"
                                                        disabled={locked}
                                                        onClick={() =>
                                                            setRestockPick((p) => ({ ...p, [r.line.id]: !r.restock }))
                                                        }
                                                        className={cn(
                                                            'inline-flex min-h-11 items-center gap-2 self-end rounded-full border px-4 text-sm font-medium transition-[background-color,border-color,color] duration-[var(--dur-fast)] disabled:opacity-50 md:min-h-9',
                                                            r.restock
                                                                ? 'border-primary bg-primary text-primary-foreground'
                                                                : 'border-input bg-background [@media(hover:hover)]:enabled:hover:bg-accent',
                                                        )}
                                                    >
                                                        {r.restock && <Check className="size-4" aria-hidden />}
                                                        Kembalikan ke stok
                                                    </button>
                                                )}
                                            </div>
                                        ) : (
                                            <p className="mt-2 text-sm text-muted-foreground">Sudah diretur semua.</p>
                                        )}
                                    </li>
                                ))}
                            </ul>
                        </section>

                        <ChoiceChips
                            label="Alasan"
                            options={RETURN_REASONS}
                            value={reason}
                            onChange={changeReason}
                            action="RET-SUBMIT"
                            disabled={locked}
                            error={errors.reason}
                        />

                        <Field label={needsNote ? 'Catatan' : 'Catatan (opsional)'} error={errors.note}>
                            <Input
                                name="note"
                                data-action="RET-SUBMIT"
                                value={note}
                                onChange={(e) => setNote(e.target.value)}
                                maxLength={200}
                                autoComplete="off"
                                onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                            />
                        </Field>

                        <ChoiceChips
                            label="Uang dikembalikan lewat"
                            options={refundMethods.map((m) => ({ value: m.id, label: m.name }))}
                            value={methodId}
                            onChange={setMethodId}
                            action="RET-SUBMIT"
                            disabled={locked}
                            error={errors.refund_method_id}
                        />
                        {method?.kind === 'cash' && (
                            <p className="text-sm text-muted-foreground">Uang tunai diambil dari laci shift Anda.</p>
                        )}
                    </fieldset>

                    {needsApproval && (
                        <p className="text-sm text-muted-foreground">
                            Setelah Simpan retur, Admin Operasional atau Owner memasukkan PIN untuk menyetujui.
                        </p>
                    )}
                </div>
            </PageBody>

            <ActionBar>
                <div className="min-w-0 flex-1">
                    <p className="text-caption text-muted-foreground">Uang dikembalikan</p>
                    <p className="tabular text-base leading-tight font-semibold" data-testid="return-refund">
                        {formatMoney(refund)}
                    </p>
                    {blocked && !busy && <p className="text-caption text-muted-foreground">{blocked}</p>}
                </div>
                <Button
                    type="button"
                    size="lg"
                    data-action="RET-SUBMIT"
                    disabled={busy || blocked !== null}
                    onClick={submit}
                >
                    {working && <Spinner />}
                    {buttonLabel}
                </Button>
            </ActionBar>
        </div>
    );
}

SaleReturn.layout = { title: 'Retur', task: true };
