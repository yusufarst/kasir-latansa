import { router } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';

import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { type Approver, ApprovalDialog } from '@/components/approvals/approval-dialog';
import { useStockCommit } from '@/components/stock/use-stock-commit';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import type { CommitOutcome } from '@/lib/commit';
import type { HttpError } from '@/lib/http';
import { cancel } from '@/routes/stock/documents';

type Reply = { document_id: number; number: string; receipt: string; replayed?: boolean };
type Body = { approval_token: string | null };

/**
 * DOC-CANCEL (KASIR-GAP-002): cancels a whole receipt while none of its stock has left. The Owner confirms
 * directly; an Admin Operasional goes through SCR-APPROVAL with the Owner's PIN and the token is sent with the
 * same idempotent commit. Rendered only while open, so each attempt starts with a fresh client_uuid.
 */
export function ReceiptCancelDialog({
    number,
    documentId,
    products,
    needsApproval,
    approvers,
    onClose,
}: {
    number: string;
    documentId: number;
    /** Distinct products on the receipt, shown to the approver. */
    products: number;
    needsApproval: boolean;
    approvers: Approver[];
    onClose: () => void;
}) {
    const online = useOnline();
    const commit = useStockCommit<Body, Reply>(() => cancel.url({ number }));
    const [stage, setStage] = useState<'confirm' | 'approve'>('confirm');
    const [token, setToken] = useState<string | null>(null);
    const [askers, setAskers] = useState<Approver[]>(approvers);
    const [notice, setNotice] = useState<string | null>(null);
    // After an unconfirmed attempt the same key is sent again.
    const [pending, setPending] = useState(false);

    const busy = commit.busy;
    const working = commit.state === 'sending' || commit.state === 'checking';
    // RC-01: an outcome still unknown is asked again with the same key before anything else.
    const locked = commit.state === 'locked';

    const finish = (out: CommitOutcome<Reply>) => {
        switch (out.kind) {
            case 'success':
                toast.success(`Penerimaan ${out.result.receipt} dibatalkan dengan ${out.result.number}.`);
                onClose();
                router.reload();
                return;
            case 'not-recorded':
                setPending(true);
                setNotice(
                    'Belum tercatat. Pilih Batalkan penerimaan lagi; data yang sama tidak akan tercatat dua kali.',
                );
                return;
            case 'unknown':
                setNotice('Koneksi terputus. Belum diketahui apakah pembatalan sudah tercatat. Pilih Periksa lagi.');
                return;
            case 'rejected': {
                setPending(false);
                // A refused cancellation never reuses its approval: the next attempt is approved again.
                setToken(null);
                const e = out.error as HttpError;
                if (e.code === 'APPROVAL_REQUIRED' || e.code === 'APPROVAL_INVALID') {
                    const given = (e.body?.details as { approvers?: Approver[] } | undefined)?.approvers;
                    if (given) setAskers(given);
                    setNotice(e.message);
                    setStage('approve');
                    return;
                }
                if (e.code === 'DOCUMENT_STATE') {
                    toast.error(e.message);
                    onClose();
                    router.reload();
                    return;
                }
                setNotice(e.message);
                return;
            }
            default:
                return;
        }
    };

    const send = async (approval: string | null) => {
        if (busy || !online) return;
        setNotice(null);
        finish(await commit.submit({ approval_token: approval }));
    };

    const confirm = async () => {
        if (locked) {
            setNotice(null);
            finish(await commit.check());
            return;
        }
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
                action="stock.receive_cancel"
                binds={{ document_id: documentId }}
                summary={{
                    rows: [
                        { label: 'Batalkan penerimaan', value: number },
                        { label: 'Produk', value: `${products} produk` },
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

    const footer = (
        <>
            <Button type="button" variant="outline" size="lg" disabled={busy && !locked} onClick={onClose}>
                Kembali
            </Button>
            <Button
                type="button"
                variant="destructive"
                size="lg"
                data-action="DOC-CANCEL"
                disabled={(busy && !locked) || !online || (needsApproval && token === null && askers.length === 0)}
                onClick={() => void confirm()}
                className="w-full md:w-auto"
            >
                {working && <Spinner />}
                {working
                    ? 'Membatalkan…'
                    : locked
                      ? 'Periksa lagi'
                      : pending
                        ? 'Batalkan penerimaan lagi'
                        : 'Batalkan penerimaan'}
            </Button>
        </>
    );

    return (
        <ResponsiveDialog
            open
            onOpenChange={(next) => !next && onClose()}
            title="Batal penerimaan"
            description={`${number}. Semua barang di penerimaan ini dikeluarkan lagi dengan jumlah dan nilai yang sama, lalu penerimaan ditandai dibatalkan.`}
            busy={busy && !locked}
            footer={footer}
        >
            <div className="grid gap-3 pt-1 text-sm">
                <p>
                    Hanya bisa selama stok dari penerimaan ini belum keluar. Bila sebagian sudah terjual atau dipakai,
                    pilih Retur ke pemasok untuk barang yang dikembalikan.
                </p>
                {needsApproval && askers.length === 0 && (
                    <p role="status" className="text-warning">
                        Perlu PIN Owner. Minta Owner membuat PIN persetujuan dulu sebelum membatalkan penerimaan.
                    </p>
                )}
                {needsApproval && askers.length > 0 && <p className="text-muted-foreground">Perlu PIN Owner.</p>}
                {!online && (
                    <p role="status" className="text-warning">
                        Menunggu koneksi
                    </p>
                )}
                {commit.state === 'checking' && (
                    <p role="status" className="text-warning">
                        Koneksi terputus. Memeriksa apakah sudah tercatat…
                    </p>
                )}
                {(commit.state === 'idle' || locked) && notice && (
                    <p role="alert" className="text-destructive">
                        {notice}
                    </p>
                )}
            </div>
        </ResponsiveDialog>
    );
}
