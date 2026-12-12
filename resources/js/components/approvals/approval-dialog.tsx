import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { useShiftCommit } from '@/components/shifts/use-shift-commit';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import type { CommitOutcome } from '@/lib/commit';
import type { HttpError } from '@/lib/http';
import { cn } from '@/lib/utils';
import { store } from '@/routes/approvals';

/** The approver list of Approvals::approversFor (SCR-APPROVAL). */
export type Approver = { id: number; name: string; role: string; lockedUntil: string | null };

/** Actions of contracts/permissions.json that the dialog is used for so far, with the words of its prompt. */
export const APPROVAL_LABEL = {
    'sales.void': 'membatalkan transaksi',
    'sales.return': 'menyimpan retur',
    'pos.discount': 'memberi diskon',
    'products.quick_register': 'mendaftarkan barang atau mengisi harga',
    'stock.receive_cancel': 'membatalkan penerimaan barang',
} as const;
export type ApprovalAction = keyof typeof APPROVAL_LABEL;

/** Who may approve each action (contracts/permissions.json approvals.actions approver_needs). */
const APPROVER_ROLES: Record<ApprovalAction, string> = {
    'sales.void': 'Admin Operasional atau Owner',
    'sales.return': 'Admin Operasional atau Owner',
    'pos.discount': 'Admin Operasional atau Owner',
    'products.quick_register': 'Admin Operasional atau Owner',
    'stock.receive_cancel': 'Owner',
};

export type Approved = { token: string; approver: string };

/** A value of the binds: a scalar, or (for a key of permissions.json list_binds) a list of rows. */
export type BindScalar = number | string | boolean | null;
export type ApprovalBinds = Record<string, BindScalar | Record<string, BindScalar>[]>;

/**
 * What the approver is asked to approve (GAP-020): label and value rows, built by the caller from the same data as
 * the binds, so the approver reads exactly what the token will back. `items` lists lines (e.g. returned goods).
 */
export type ApprovalSummary = { rows: { label: string; value: string }[]; items?: string[] };

/** The same content in any order gives the same signature: a token is kept only while its content is unchanged. */
export function bindsSignature(binds: ApprovalBinds): string {
    const norm = (v: unknown): unknown => {
        if (Array.isArray(v))
            return v
                .map(norm)
                .map((x) => JSON.stringify(x))
                .sort();
        if (v !== null && typeof v === 'object')
            return Object.fromEntries(
                Object.keys(v)
                    .sort()
                    .map((k) => [k, norm((v as Record<string, unknown>)[k])]),
            );
        return v;
    };
    return JSON.stringify(norm(binds));
}

type Reply = { token: string; approver: string; expires_at: string; replayed?: boolean };
type Body = { action: ApprovalAction; binds: ApprovalBinds; approver_id: number; pin: string };

const PIN_DIGITS = 6;

/** "14:35" of an ISO instant, in WIB. */
function clock(iso: string): string {
    const parts = new Intl.DateTimeFormat('id-ID', {
        timeZone: 'Asia/Jakarta',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date(iso));
    return parts
        .filter((p) => p.type === 'hour' || p.type === 'minute')
        .map((p) => p.value)
        .join(':');
}

/**
 * SCR-APPROVAL (APPR-SUBMIT, APPR-BACK): read what is to be approved, choose an approver, type the 6-digit PIN on the requester's device and
 * hand the single-use token back to the caller, which sends it with its own commit. The PIN submits on the sixth
 * digit. A wrong PIN shows the remaining attempts; a locked approver is listed disabled with the unlock time
 * (RC-06). One idempotent commit per grant: a lost answer is retried with the same key and never asks twice.
 * Rendered only while it is needed, so every request starts with fresh state.
 */
export function ApprovalDialog({
    action,
    binds,
    summary,
    approvers,
    onApproved,
    onBack,
}: {
    action: ApprovalAction;
    binds: ApprovalBinds;
    summary: ApprovalSummary;
    approvers: Approver[];
    onApproved: (approved: Approved) => void;
    onBack: () => void;
}) {
    const online = useOnline();
    const commit = useShiftCommit<Body, Reply>(() => store.url());
    const [locked, setLocked] = useState<Record<number, string>>({});
    const available = approvers.filter((a) => a.lockedUntil === null && !(a.id in locked));
    const [chosen, setChosen] = useState<number | null>(available.length === 1 ? available[0].id : null);
    const [pin, setPin] = useState('');
    const [notice, setNotice] = useState<{ tone: 'info' | 'error'; text: string } | null>(null);
    const pinRef = useRef<HTMLInputElement>(null);

    const busy = commit.busy;
    const working = commit.state === 'sending' || commit.state === 'checking';
    const selected = chosen !== null && available.some((a) => a.id === chosen) ? chosen : null;
    const complete = pin.length === PIN_DIGITS;
    let blocked: string | null = null;
    if (selected === null) blocked = 'Pilih penyetuju.';
    else if (!complete) blocked = `Ketik PIN ${PIN_DIGITS} angka.`;
    else if (!online) blocked = 'Menunggu koneksi';

    useEffect(() => {
        if (selected !== null) pinRef.current?.focus();
    }, [selected]);

    const finish = (out: CommitOutcome<Reply>) => {
        switch (out.kind) {
            case 'success':
                toast.success(`Disetujui oleh ${out.result.approver}`);
                onApproved({ token: out.result.token, approver: out.result.approver });
                return;
            case 'not-recorded':
                setNotice({ tone: 'info', text: 'Belum tercatat. Coba lagi.' });
                return;
            case 'rejected': {
                const e = out.error as HttpError;
                setNotice({ tone: 'error', text: e.message });
                if (e.code === 'PIN_INVALID' || e.code === 'PIN_LOCKED') {
                    setPin('');
                    window.setTimeout(() => pinRef.current?.focus(), 0);
                }
                if (e.code === 'PIN_LOCKED' && selected !== null) {
                    const until = /(\d{2}:\d{2})/.exec(e.message)?.[1] ?? '';
                    setLocked((l) => ({ ...l, [selected]: until }));
                    setChosen(null);
                }
                return;
            }
            default:
                return;
        }
    };

    const submit = async (digits: string) => {
        if (busy || selected === null || digits.length !== PIN_DIGITS || !online) return;
        setNotice(null);
        finish(await commit.submit({ action, binds, approver_id: selected, pin: digits }));
    };

    const onPin = (value: string) => {
        const digits = value.replace(/\D/g, '').slice(0, PIN_DIGITS);
        setPin(digits);
        // APPR-SUBMIT: the sixth digit submits.
        if (digits.length === PIN_DIGITS) void submit(digits);
    };

    const footer = (
        <>
            <Button type="button" variant="outline" size="lg" data-action="APPR-BACK" disabled={busy} onClick={onBack}>
                Kembali
            </Button>
            {approvers.length > 0 && (
                <Button
                    type="button"
                    size="lg"
                    data-action="APPR-SUBMIT"
                    disabled={busy || blocked !== null}
                    onClick={() => void submit(pin)}
                    className="w-full md:w-auto"
                >
                    {working && <Spinner />}
                    {working ? 'Memeriksa…' : 'Setujui'}
                </Button>
            )}
        </>
    );

    return (
        <ResponsiveDialog
            open
            onOpenChange={(next) => !next && onBack()}
            title="Perlu persetujuan"
            description={`Perlu persetujuan ${APPROVER_ROLES[action]} untuk ${APPROVAL_LABEL[action]}.`}
            busy={busy}
            footer={footer}
        >
            <div className="grid gap-4 pt-1">
                {commit.state === 'checking' && (
                    <Alert role="status" className="border-warning/40 bg-warning-tint">
                        <span className="col-start-2">Koneksi terputus. Memeriksa apakah sudah tercatat…</span>
                    </Alert>
                )}
                {commit.state === 'locked' && (
                    <Alert role="alert" className="border-warning/40 bg-warning-tint">
                        <div className="col-start-2 grid gap-2">
                            <span>Belum bisa memastikan persetujuan tercatat. Layar dikunci supaya tidak dobel.</span>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-action="APPR-SUBMIT"
                                onClick={() => void submit(pin)}
                            >
                                Periksa lagi
                            </Button>
                        </div>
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

                <section
                    aria-label="Yang disetujui"
                    data-testid="approval-summary"
                    className="grid gap-2 rounded-lg border bg-muted/40 px-3 py-2.5"
                >
                    <span className="text-xs font-medium text-muted-foreground">Yang disetujui</span>
                    <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-sm">
                        {summary.rows.map((row) => (
                            <div key={row.label} className="contents">
                                <dt className="text-muted-foreground">{row.label}</dt>
                                <dd className="tabular text-right font-medium break-words">{row.value}</dd>
                            </div>
                        ))}
                    </dl>
                    {summary.items && summary.items.length > 0 && (
                        <ul className="grid gap-0.5 border-t pt-2 text-sm">
                            {summary.items.map((item, i) => (
                                <li key={i} className="break-words">
                                    {item}
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                {approvers.length === 0 ? (
                    <p role="status" className="text-sm text-muted-foreground">
                        Belum ada {APPROVER_ROLES[action]} dengan PIN yang bisa menyetujui di outlet ini.
                    </p>
                ) : (
                    <>
                        <div role="radiogroup" aria-label="Penyetuju" className="grid gap-2">
                            <span className="text-sm font-medium">Penyetuju</span>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {approvers.map((a) => {
                                    const until =
                                        a.lockedUntil !== null ? clock(a.lockedUntil) : (locked[a.id] ?? null);
                                    const isLocked = a.lockedUntil !== null || a.id in locked;
                                    return (
                                        <button
                                            key={a.id}
                                            type="button"
                                            role="radio"
                                            aria-checked={a.id === selected}
                                            data-action="APPR-SUBMIT"
                                            disabled={busy || isLocked}
                                            onClick={() => {
                                                setChosen(a.id);
                                                setNotice(null);
                                            }}
                                            className={cn(
                                                'flex min-h-12 flex-col items-start justify-center rounded-lg border px-3 py-1.5 text-left transition-[background-color,border-color,color] duration-[var(--dur-fast)] disabled:opacity-60',
                                                a.id === selected
                                                    ? 'border-primary bg-primary text-primary-foreground'
                                                    : 'border-input bg-background [@media(hover:hover)]:enabled:hover:bg-accent',
                                            )}
                                        >
                                            <span className="text-sm font-medium">{a.name}</span>
                                            <span
                                                className={cn(
                                                    'text-xs',
                                                    a.id === selected
                                                        ? 'text-primary-foreground/80'
                                                        : 'text-muted-foreground',
                                                )}
                                            >
                                                {isLocked ? `Terkunci${until ? ` sampai ${until}` : ''}` : a.role}
                                            </span>
                                        </button>
                                    );
                                })}
                            </div>
                        </div>

                        <div className="grid gap-1.5">
                            <label htmlFor="approval-pin" className="text-sm font-medium">
                                PIN penyetuju
                            </label>
                            <Input
                                id="approval-pin"
                                ref={pinRef}
                                type="password"
                                name="pin"
                                data-action="APPR-SUBMIT"
                                inputMode="numeric"
                                pattern="[0-9]*"
                                autoComplete="off"
                                maxLength={PIN_DIGITS}
                                value={pin}
                                disabled={busy || selected === null}
                                onChange={(e) => onPin(e.target.value)}
                                onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                aria-describedby="approval-pin-help"
                                className="tabular tracking-[0.4em]"
                            />
                            <p id="approval-pin-help" className="text-caption text-muted-foreground">
                                Penyetuju mengetik PIN {PIN_DIGITS} angka di perangkat ini.
                            </p>
                        </div>
                    </>
                )}

                {approvers.length > 0 && blocked && !busy && <p className="text-sm text-muted-foreground">{blocked}</p>}
            </div>
        </ResponsiveDialog>
    );
}
