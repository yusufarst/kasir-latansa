import { router } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

import { Field, focusFirstError } from '@/components/app/field';
import { type Approver, ApprovalDialog } from '@/components/approvals/approval-dialog';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { ChoiceChips } from '@/components/sales/choice-chips';
import { useShiftCommit } from '@/components/shifts/use-shift-commit';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import type { CommitOutcome } from '@/lib/commit';
import { formatMoney } from '@/lib/format';
import type { HttpError } from '@/lib/http';
import { VOID_REASONS, type VoidReason } from '@/lib/sales';
import { cn } from '@/lib/utils';
import { voidMethod } from '@/routes/sales';

type Reply = { sale_id: number; number: string; status: 'VOIDED'; replayed?: boolean };
type Body = { reason: VoidReason; note: string | null; approval_token: string | null };

/**
 * SALE-VOID: the confirmation dialog of docs/04 §9.3 with the reason and the consequence. A Kasir (no
 * sales.void) goes through SCR-APPROVAL after confirming; the token is sent with the same idempotent commit.
 * Rendered only while open, so each attempt starts with a fresh client_uuid.
 */
export function VoidDialog({
    number,
    saleId,
    total,
    cashOut,
    needsApproval,
    approvers,
    onClose,
}: {
    number: string;
    saleId: number;
    /** The sale's total, shown to the approver. */
    total: number;
    /** Cash that leaves the drawer of the sale's shift: the sum of its cash payments. */
    cashOut: number;
    needsApproval: boolean;
    approvers: Approver[];
    onClose: () => void;
}) {
    const online = useOnline();
    const commit = useShiftCommit<Body, Reply>(() => voidMethod.url({ number }));
    const [reason, setReason] = useState<VoidReason | null>(null);
    const [note, setNote] = useState('');
    const [stage, setStage] = useState<'confirm' | 'approve'>('confirm');
    const [token, setToken] = useState<string | null>(null);
    const [askers, setAskers] = useState<Approver[]>(approvers);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [notice, setNotice] = useState<{ tone: 'info' | 'error'; text: string } | null>(null);
    // After an unconfirmed attempt the same key is sent again, so the entry must not change.
    const [pending, setPending] = useState(false);
    const body = useRef<HTMLDivElement>(null);

    const busy = commit.busy;
    const working = commit.state === 'sending' || commit.state === 'checking';
    const needsNote = reason === 'lainnya';
    let blocked: string | null = null;
    if (reason === null) blocked = 'Pilih alasan pembatalan.';
    else if (needsNote && note.trim() === '') blocked = 'Tulis alasan pembatalan.';
    else if (!online) blocked = 'Menunggu koneksi';

    const finish = (out: CommitOutcome<Reply>) => {
        switch (out.kind) {
            case 'success':
                toast.success(`Transaksi ${number} dibatalkan.`);
                onClose();
                router.reload();
                return;
            case 'not-recorded':
                setPending(true);
                setNotice({
                    tone: 'info',
                    text: 'Belum tercatat. Pilih Batalkan lagi; data yang sama tidak akan tercatat dua kali.',
                });
                return;
            case 'rejected': {
                setPending(false);
                // A refused void never reuses its approval: the next attempt is approved again.
                setToken(null);
                const e = out.error as HttpError;
                if (e.code === 'APPROVAL_REQUIRED' || e.code === 'APPROVAL_INVALID') {
                    // RC-06: an approval that expired or was never given is requested again.
                    setToken(null);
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
                    setNotice(null);
                    focusFirstError(body.current);
                    return;
                }
                if (e.code === 'VOID_NOT_ALLOWED' || e.code === 'DOCUMENT_STATE') {
                    toast.error(e.message);
                    onClose();
                    router.reload();
                    return;
                }
                setNotice({ tone: 'error', text: e.message });
                return;
            }
            default:
                return;
        }
    };

    const send = async (approval: string | null) => {
        if (busy || blocked !== null || reason === null) return;
        setErrors({});
        setNotice(null);
        const trimmed = note.trim();
        finish(await commit.submit({ reason, note: trimmed === '' ? null : trimmed, approval_token: approval }));
    };

    const confirm = () => {
        if (needsApproval && token === null) {
            setNotice(null);
            setStage('approve');
            return;
        }
        void send(token);
    };

    if (stage === 'approve') {
        return (
            <ApprovalDialog
                action="sales.void"
                binds={{ sale_id: saleId }}
                summary={{
                    rows: [
                        { label: 'Batalkan', value: number },
                        { label: 'Total', value: formatMoney(total) },
                        ...(cashOut > 0 ? [{ label: 'Uang keluar dari laci', value: formatMoney(cashOut) }] : []),
                    ],
                }}
                approvers={askers}
                onBack={() => setStage('confirm')}
                onApproved={(approved) => {
                    setToken(approved.token);
                    setStage('confirm');
                    void send(approved.token);
                }}
            />
        );
    }

    const consequence =
        cashOut > 0
            ? `Stok dikembalikan dan uang ${formatMoney(cashOut)} keluar dari laci shift ini. Transaksi tidak dihitung di penjualan.`
            : 'Stok dikembalikan. Transaksi tidak dihitung di penjualan.';

    const footer = (
        <>
            <Button type="button" variant="outline" size="lg" data-action="SALE-VOID" disabled={busy} onClick={onClose}>
                Kembali
            </Button>
            <Button
                type="button"
                variant="destructive"
                size="lg"
                data-action="SALE-VOID"
                disabled={busy || blocked !== null}
                onClick={confirm}
                className="w-full md:w-auto"
            >
                {working && <Spinner />}
                {working ? 'Membatalkan…' : pending ? 'Batalkan lagi' : 'Batalkan transaksi'}
            </Button>
        </>
    );

    return (
        <ResponsiveDialog
            open
            onOpenChange={(next) => !next && onClose()}
            title="Batalkan transaksi"
            description={`${number}. ${consequence}`}
            busy={busy}
            footer={footer}
        >
            <div ref={body} className="grid gap-4 pt-1">
                {commit.state === 'checking' && (
                    <p role="status" className="text-sm text-warning">
                        Koneksi terputus. Memeriksa apakah sudah tercatat…
                    </p>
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

                <ChoiceChips
                    label="Alasan"
                    options={VOID_REASONS}
                    value={reason}
                    onChange={setReason}
                    action="SALE-VOID"
                    disabled={busy || pending}
                    error={errors.reason}
                />

                <Field label={needsNote ? 'Catatan' : 'Catatan (opsional)'} error={errors.note}>
                    <Input
                        name="note"
                        data-action="SALE-VOID"
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                        disabled={busy || pending}
                        maxLength={200}
                        autoComplete="off"
                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                    />
                </Field>

                {needsApproval && (
                    <p className="text-sm text-muted-foreground">
                        Setelah ini, Admin Operasional atau Owner memasukkan PIN untuk menyetujui.
                    </p>
                )}
                {blocked && !busy && <p className="text-sm text-muted-foreground">{blocked}</p>}
            </div>
        </ResponsiveDialog>
    );
}
