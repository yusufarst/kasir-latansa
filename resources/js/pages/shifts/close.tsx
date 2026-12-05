import { Head, Link, router } from '@inertiajs/react';
import { Check, ChevronDown } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';

import { ActionBar } from '@/components/app/action-bar';
import { Field, focusFirstError } from '@/components/app/field';
import { PageBody } from '@/components/app/page-header';
import { MoneyInput } from '@/components/pos/money-input';
import { PrintRecap } from '@/components/shifts/print-recap';
import { NoncashLine, type ShiftSummary } from '@/components/shifts/shift-figures';
import { Difference } from '@/components/shifts/shift-status';
import { useShiftCommit } from '@/components/shifts/use-shift-commit';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import type { CommitOutcome } from '@/lib/commit';
import { formatDateTimeCompact, formatMoney, formatTime, todayWib } from '@/lib/format';
import type { HttpError } from '@/lib/http';
import { denominationTotal, differenceWord, digitsToInt } from '@/lib/shift';
import { cn } from '@/lib/utils';
import { logout } from '@/routes';
import { index as posIndex } from '@/routes/pos';
import { close, count, resume, show } from '@/routes/shifts';

type Props = { shift: ShiftSummary; denominations: number[] };
type Step = 1 | 2 | 3;

type CountReply = { seq: number; counted_cash: number; expected_cash: number; difference: number };
type CountBody = { counted_cash: number; denominations: Record<string, number> | null } & Record<string, unknown>;
type CloseReply = { shift_id: number; difference: number };
type CloseBody = { note: string | null } & Record<string, unknown>;
type ResumeReply = { shift_id: number };

const STEPS = ['Hitung uang', 'Cocokkan', 'Selesai'] as const;
const money = new Intl.NumberFormat('id-ID');

function initialStep(status: ShiftSummary['status']): Step {
    return status === 'CLOSED' ? 3 : status === 'COUNTED' ? 2 : 1;
}

function Stepper({ step }: { step: Step }) {
    return (
        <ol aria-label="Langkah" className="mb-5 flex items-center gap-2 text-sm">
            {STEPS.map((label, i) => {
                const n = (i + 1) as Step;
                const done = n < step;
                return (
                    <li
                        key={label}
                        aria-current={n === step ? 'step' : undefined}
                        className={cn(
                            'flex items-center gap-1.5',
                            n === step ? 'font-semibold text-foreground' : 'text-muted-foreground',
                        )}
                    >
                        <span
                            aria-hidden
                            className={cn(
                                'inline-flex size-6 items-center justify-center rounded-full border text-xs',
                                n === step && 'border-primary bg-primary text-primary-foreground',
                                done && 'border-success bg-success-tint text-success',
                            )}
                        >
                            {done ? <Check className="size-3.5" /> : n}
                        </span>
                        <span>{label}</span>
                        {i < STEPS.length - 1 && (
                            <span aria-hidden className="mx-1 hidden h-px w-6 bg-border sm:block" />
                        )}
                    </li>
                );
            })}
        </ol>
    );
}

function Bar({ primary, secondary }: { primary?: ReactNode; secondary?: ReactNode }) {
    return (
        <ActionBar>
            <div className="flex w-full flex-col-reverse gap-2 md:flex-row md:items-center md:justify-between">
                <div className="grid grid-cols-2 gap-2 md:flex">{secondary}</div>
                {primary}
            </div>
        </ActionBar>
    );
}

/** SCR-SHIFT-CLOSE (W-06): blind count, reveal, close with the difference note, recap. */
export default function ShiftClose({ shift, denominations }: Props) {
    const online = useOnline();
    const [step, setStep] = useState<Step>(initialStep(shift.status));
    const mounted = useRef(false);
    const heading = useRef<HTMLHeadingElement>(null);
    const body = useRef<HTMLDivElement>(null);

    // Step 1 entry
    const [typed, setTyped] = useState<number | null>(null);
    const [useDenoms, setUseDenoms] = useState(false);
    const [piece, setPiece] = useState<Record<number, number>>({});
    const [other, setOther] = useState<number | null>(null);
    const [counted, setCounted] = useState<{ counted: number; expected: number; difference: number } | null>(null);
    // Step 2 entry
    const [note, setNote] = useState(shift.note ?? '');
    const [closedDifference, setClosedDifference] = useState<number | null>(null);

    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<{ tone: 'info' | 'error'; text: string } | null>(null);
    const [pending, setPending] = useState<'count' | 'close' | 'resume' | null>(null);
    const [leaving, setLeaving] = useState(false);

    const countCommit = useShiftCommit<CountBody, CountReply>(() => count.url({ shift: shift.id }));
    const closeCommit = useShiftCommit<CloseBody, CloseReply>(() => close.url({ shift: shift.id }));
    const resumeCommit = useShiftCommit<Record<string, never>, ResumeReply>(() => resume.url({ shift: shift.id }));
    const busy = countCommit.busy || closeCommit.busy || resumeCommit.busy;

    useEffect(() => {
        if (!mounted.current) {
            mounted.current = true;
            return;
        }
        heading.current?.focus();
    }, [step]);

    const total = useDenoms ? denominationTotal(piece, other ?? 0) : typed;
    const figures = counted ?? {
        counted: shift.countedCash ?? 0,
        expected: shift.expectedCash ?? 0,
        difference: shift.difference ?? 0,
    };
    const difference = step === 3 ? (closedDifference ?? shift.difference ?? 0) : figures.difference;

    const reject = (out: Extract<CommitOutcome<unknown>, { kind: 'rejected' }>) => {
        setPending(null);
        const e = out.error as HttpError;
        if (e.code === 'VALIDATION') {
            const fields: Record<string, string> = {};
            for (const [k, v] of Object.entries(e.body?.fields ?? {})) fields[k] = String(Array.isArray(v) ? v[0] : v);
            setErrors(fields);
            setNotice(null);
            focusFirstError(body.current);
            return;
        }
        setNotice({ tone: 'error', text: e.message });
        // The shift moved on elsewhere (closed, resumed): show what the server says now.
        if (['SHIFT_NOT_OPEN', 'SHIFT_COUNTED', 'DOCUMENT_STATE'].includes(e.code)) {
            router.reload({ onSuccess: () => setStep(initialStep(shift.status)) });
        }
    };

    const unconfirmed = (which: 'count' | 'close' | 'resume', text: string) => {
        setPending(which);
        setNotice({ tone: 'info', text });
    };

    const submitCount = async () => {
        if (busy || total === null) return;
        setErrors({});
        setNotice(null);
        const filled = Object.entries(piece).filter(([, n]) => n > 0);
        const out = await countCommit.submit({
            counted_cash: total,
            denominations: useDenoms && filled.length > 0 ? Object.fromEntries(filled) : null,
        });
        if (out.kind === 'success') {
            setPending(null);
            setCounted({
                counted: out.result.counted_cash,
                expected: out.result.expected_cash,
                difference: out.result.difference,
            });
            setStep(2);
            router.reload({ only: ['shift'] });
        } else if (out.kind === 'not-recorded') {
            unconfirmed(
                'count',
                'Belum bisa memastikan hitungan tercatat. Pilih Lanjut lagi; data yang sama tidak akan tercatat dua kali.',
            );
        } else if (out.kind === 'rejected') reject(out);
    };

    const submitClose = async () => {
        if (busy) return;
        setErrors({});
        setNotice(null);
        const trimmed = note.trim();
        const out = await closeCommit.submit({ note: trimmed === '' ? null : trimmed });
        if (out.kind === 'success') {
            setPending(null);
            setClosedDifference(out.result.difference);
            setStep(3);
            router.reload({ only: ['shift'] });
        } else if (out.kind === 'not-recorded') {
            unconfirmed(
                'close',
                'Belum bisa memastikan shift tertutup. Pilih Tutup shift lagi; data yang sama tidak akan tercatat dua kali.',
            );
        } else if (out.kind === 'rejected') reject(out);
    };

    const submitResume = async () => {
        if (busy) return;
        setNotice(null);
        const out = await resumeCommit.submit({});
        if (out.kind === 'success') {
            router.visit(shift.own ? posIndex.url() : show.url({ shift: shift.id }));
        } else if (out.kind === 'not-recorded') {
            unconfirmed('resume', 'Belum bisa memastikan shift dibuka lagi. Pilih Kembali berjualan lagi.');
        } else if (out.kind === 'rejected') reject(out);
    };

    const recount = () => {
        setTyped(null);
        setPiece({});
        setOther(null);
        setUseDenoms(false);
        setErrors({});
        setNotice(null);
        setStep(1);
    };

    const spinner = (active: boolean) => (active ? <Spinner /> : null);

    // ---- Step 1: count ---------------------------------------------------------------------------
    let countReason: string | null = null;
    if (total === null) countReason = 'Isi total uang di laci.';
    else if (!online) countReason = 'Menunggu koneksi';

    const status = step === 1 ? shift.status : 'COUNTED';
    const canResume = shift.status === 'COUNTED';

    const resumeButton = (
        <Button
            type="button"
            variant="outline"
            size="lg"
            data-action="CLOSE-RESUME"
            disabled={busy || !online}
            onClick={() => void submitResume()}
        >
            {spinner(resumeCommit.busy)}
            Kembali berjualan
        </Button>
    );

    const notices = (
        <>
            {busy && !notice && (
                <Alert role="status" className="mb-4 border-warning/40 bg-warning-tint">
                    <span className="col-start-2">
                        {countCommit.state === 'checking' || closeCommit.state === 'checking'
                            ? 'Koneksi terputus. Memeriksa apakah sudah tercatat…'
                            : 'Menyimpan…'}
                    </span>
                </Alert>
            )}
            {!busy && notice && (
                <p
                    role={notice.tone === 'error' ? 'alert' : 'status'}
                    className={cn(
                        'mb-4 text-sm',
                        notice.tone === 'error' ? 'text-destructive' : 'text-muted-foreground',
                    )}
                >
                    {notice.text}
                </p>
            )}
        </>
    );

    return (
        <>
            <PageBody width="task" className="pb-4">
                <Head title="Tutup shift" />
                <div className="pb-4">
                    <h1 ref={heading} tabIndex={-1} className="text-title-page outline-none">
                        Tutup shift
                    </h1>
                    <p className="mt-0.5 text-sm text-muted-foreground">
                        {shift.cashier} · buka{' '}
                        {shift.businessDate === todayWib()
                            ? formatTime(shift.openedAt)
                            : formatDateTimeCompact(shift.openedAt)}
                    </p>
                </div>
                <Stepper step={step} />
                <div ref={body}>
                    {notices}

                    {step === 1 && (
                        <section aria-label="Hitung uang" className="grid gap-4">
                            <p className="text-sm">Hitung semua uang tunai di laci.</p>
                            <Field label="Total uang di laci" error={errors.counted_cash}>
                                <MoneyInput
                                    name="counted_cash"
                                    data-action="CLOSE-COUNT"
                                    amount={total}
                                    onAmount={setTyped}
                                    readOnly={useDenoms}
                                    disabled={busy || pending === 'count'}
                                    maxLength={13}
                                    onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                    autoFocus
                                />
                            </Field>

                            <div>
                                <button
                                    type="button"
                                    data-action="CLOSE-DENOMS"
                                    aria-expanded={useDenoms}
                                    aria-controls="denominations"
                                    disabled={busy || pending === 'count'}
                                    onClick={() => setUseDenoms((v) => !v)}
                                    className="inline-flex min-h-11 items-center gap-1.5 rounded-md text-sm font-medium md:min-h-9"
                                >
                                    <ChevronDown
                                        className={cn(
                                            'size-4 transition-transform duration-[var(--dur-base)]',
                                            useDenoms && 'rotate-180',
                                        )}
                                        aria-hidden
                                    />
                                    Hitung per pecahan
                                </button>
                                {useDenoms && (
                                    <div id="denominations" className="mt-2 grid gap-2 sm:grid-cols-2 sm:gap-x-6">
                                        {denominations.map((value) => {
                                            const n = piece[value] ?? 0;
                                            return (
                                                <div key={value} className="flex items-center gap-2">
                                                    <label
                                                        htmlFor={`denom-${value}`}
                                                        className="tabular w-20 shrink-0 text-right text-sm"
                                                    >
                                                        {money.format(value)} ×
                                                    </label>
                                                    <Input
                                                        id={`denom-${value}`}
                                                        name={`denom-${value}`}
                                                        data-action="CLOSE-COUNT"
                                                        inputMode="numeric"
                                                        autoComplete="off"
                                                        value={n === 0 ? '' : String(n)}
                                                        placeholder="0"
                                                        disabled={busy || pending === 'count'}
                                                        onChange={(e) =>
                                                            setPiece((p) => ({
                                                                ...p,
                                                                [value]: digitsToInt(e.target.value, 5) ?? 0,
                                                            }))
                                                        }
                                                        onFocus={(e) => e.target.select()}
                                                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                                        className="tabular w-20 shrink-0"
                                                    />
                                                    <span className="tabular min-w-0 flex-1 text-right text-sm text-muted-foreground">
                                                        {money.format(value * n)}
                                                    </span>
                                                </div>
                                            );
                                        })}
                                        <div className="flex items-center gap-2 sm:col-span-2">
                                            <label htmlFor="denom-other" className="w-20 shrink-0 text-right text-sm">
                                                Lainnya (Rp)
                                            </label>
                                            <MoneyInput
                                                id="denom-other"
                                                name="denom-other"
                                                data-action="CLOSE-COUNT"
                                                amount={other}
                                                onAmount={setOther}
                                                disabled={busy || pending === 'count'}
                                                maxLength={13}
                                                onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                                className="max-w-48"
                                            />
                                        </div>
                                    </div>
                                )}
                            </div>
                            {countReason && !busy && <p className="text-sm text-muted-foreground">{countReason}</p>}
                        </section>
                    )}

                    {step === 2 && (
                        <section aria-label="Cocokkan" className="grid gap-4">
                            <dl className="divide-y rounded-lg border bg-card px-4">
                                <div className="flex items-baseline justify-between gap-4 py-2">
                                    <dt className="text-sm text-muted-foreground">Seharusnya di laci</dt>
                                    <dd data-testid="expected-cash" className="text-figure tabular">
                                        {formatMoney(figures.expected)}
                                    </dd>
                                </div>
                                <div className="flex items-baseline justify-between gap-4 py-2">
                                    <dt className="text-sm text-muted-foreground">Hasil hitung</dt>
                                    <dd data-testid="counted-cash" className="text-figure tabular">
                                        {formatMoney(figures.counted)}
                                    </dd>
                                </div>
                                <div className="flex items-baseline justify-between gap-4 py-2">
                                    <dt className="text-sm text-muted-foreground">Selisih</dt>
                                    <dd data-testid="difference" className="text-figure tabular">
                                        {figures.difference === 0 ? 'Cocok' : <Difference value={figures.difference} />}
                                    </dd>
                                </div>
                            </dl>
                            <NoncashLine shift={shift} />
                            {shift.firstCountedCash !== null && shift.firstCountedCash !== figures.counted && (
                                <p className="text-sm text-muted-foreground">
                                    Hitungan pertama: {formatMoney(shift.firstCountedCash)}. Hitungan pertama tetap
                                    tersimpan.
                                </p>
                            )}
                            {figures.difference !== 0 && (
                                <Field label="Catatan selisih (wajib)" error={errors.note}>
                                    <textarea
                                        name="note"
                                        data-action="CLOSE-SUBMIT"
                                        rows={3}
                                        maxLength={500}
                                        value={note}
                                        disabled={busy || pending === 'close'}
                                        onChange={(e) => setNote(e.target.value)}
                                        className="w-full min-w-0 rounded-md border border-input bg-background px-3 py-2 text-base text-foreground transition-[border-color] duration-[var(--dur-fast)] outline-none placeholder:text-muted-foreground focus-visible:border-ring disabled:cursor-not-allowed disabled:bg-muted disabled:opacity-70 aria-invalid:border-destructive md:text-sm"
                                    />
                                </Field>
                            )}
                        </section>
                    )}

                    {step === 3 && (
                        <section aria-label="Selesai" className="grid justify-items-center gap-3 py-6 text-center">
                            <span className="inline-flex size-12 items-center justify-center rounded-full bg-success-tint text-success">
                                <Check className="size-6" aria-hidden />
                            </span>
                            <h2 className="text-title-section" data-testid="closed-summary">
                                Shift ditutup {formatTime(shift.closedAt ?? new Date())} ·{' '}
                                {difference === 0
                                    ? 'selisih Rp 0, cocok'
                                    : `selisih ${differenceWord(difference).toLowerCase()} ${formatMoney(Math.abs(difference))}`}
                            </h2>
                            <div className="mt-2 flex flex-wrap items-center justify-center gap-2">
                                <PrintRecap shiftId={shift.id} action="CLOSE-PRINT" />
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="lg"
                                    data-action="CLOSE-LOGOUT"
                                    disabled={leaving}
                                    onClick={() => {
                                        setLeaving(true);
                                        router.post(logout.url(), {}, { onFinish: () => setLeaving(false) });
                                    }}
                                >
                                    Keluar
                                </Button>
                                {shift.own && (
                                    <Button asChild variant="outline" size="lg">
                                        <Link href={posIndex.url()} data-action="CLOSE-NEW">
                                            Buka shift baru
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        </section>
                    )}
                </div>
            </PageBody>

            {step === 1 && (
                <Bar
                    secondary={
                        status === 'OPEN' ? (
                            shift.own ? (
                                <Button asChild variant="outline" size="lg" className="col-span-2">
                                    <Link href={posIndex.url()} data-action="CLOSE-BACK-POS">
                                        Kembali berjualan
                                    </Link>
                                </Button>
                            ) : null
                        ) : (
                            canResume && <span className="col-span-2 grid">{resumeButton}</span>
                        )
                    }
                    primary={
                        <Button
                            type="button"
                            size="lg"
                            data-action="CLOSE-COUNT"
                            disabled={busy || countReason !== null}
                            onClick={() => void submitCount()}
                            className="w-full md:w-auto"
                        >
                            {spinner(countCommit.busy)}
                            {countCommit.busy ? 'Menyimpan…' : pending === 'count' ? 'Lanjut lagi' : 'Lanjut'}
                        </Button>
                    }
                />
            )}

            {step === 2 && (
                <Bar
                    secondary={
                        <>
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                data-action="CLOSE-RECOUNT"
                                disabled={busy}
                                onClick={recount}
                            >
                                Hitung ulang
                            </Button>
                            {resumeButton}
                        </>
                    }
                    primary={
                        <div className="grid gap-1 md:justify-items-end">
                            <Button
                                type="button"
                                size="lg"
                                data-action="CLOSE-SUBMIT"
                                disabled={busy || !online || (figures.difference !== 0 && note.trim() === '')}
                                onClick={() => void submitClose()}
                                className="w-full md:w-auto"
                            >
                                {spinner(closeCommit.busy)}
                                {closeCommit.busy
                                    ? 'Menutup…'
                                    : pending === 'close'
                                      ? 'Tutup shift lagi'
                                      : 'Tutup shift'}
                            </Button>
                            {!busy && figures.difference !== 0 && note.trim() === '' && (
                                <p className="text-caption text-muted-foreground">Tulis catatan selisih.</p>
                            )}
                            {!busy && !online && <p className="text-caption text-muted-foreground">Menunggu koneksi</p>}
                        </div>
                    }
                />
            )}
        </>
    );
}

ShiftClose.layout = { title: 'Tutup shift', task: true };
