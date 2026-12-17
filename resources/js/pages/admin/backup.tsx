import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { DatabaseBackup } from 'lucide-react';
import { type ChangeEvent, useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { FormAlert } from '@/components/app/form-alert';
import { ListEmpty, ListLoading } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ConfirmExternalDialog } from '@/components/backup/confirm-external-dialog';
import { RecoveryStart } from '@/components/backup/recovery-start';
import { ROW_GRID, RunRow } from '@/components/backup/run-row';
import { StatusStrip, Warnings } from '@/components/backup/status-strip';
import { useCopy } from '@/components/backup/use-copy';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { findSavePicker } from '@/lib/backup-transfer';
import { failureText, type History, isActive, type Run, type Summary } from '@/lib/backup';
import type { StartForm } from '@/lib/recovery';
import { cn } from '@/lib/utils';
import { newUuid } from '@/lib/uuid';
import { index, store } from '@/routes/admin/backup';

type Props = {
    status: Summary;
    history: History;
    active: { uuid: string; status: string; kind: string } | null;
    recovery: StartForm;
};

const POLL_MS = 3000;
// 'recovery' is included so the recovery dialog's package list picks up a run that just reached VERIFIED
// (PREACC-KSR-02): without it, the lazy `recovery` prop stays from the initial load while this poll refreshes.
const ONLY = ['status', 'history', 'active', 'recovery'];

/** Where "Buat backup sekarang" is blocked, and why (BKP-NOW: key set, none queued or running, online). */
function blockedReason(summary: Summary, active: Props['active'], online: boolean): string | null {
    if (!online) return 'Menunggu koneksi.';
    if (!summary.key.set) return 'Atur kunci backup dulu.';
    if (active !== null) return 'Backup sedang berjalan. Tunggu sampai selesai.';
    return null;
}

/** Toasts when a backup this page was watching finishes (BKP-NOW ok: "Backup selesai dan terverifikasi."). */
function useFinishedToast(active: Props['active'], runs: Run[]): void {
    const watched = useRef<Set<string>>(new Set());
    useEffect(() => {
        if (active) watched.current.add(active.uuid);
        for (const uuid of [...watched.current]) {
            if (active?.uuid === uuid) continue;
            const run = runs.find((r) => r.uuid === uuid);
            if (!run || isActive(run)) continue;
            watched.current.delete(uuid);
            if (run.status === 'VERIFIED') toast.success('Backup selesai dan terverifikasi.');
            else if (run.status === 'FAILED')
                toast.error(`Backup gagal. ${failureText(run.failure_reason)}`, { duration: Infinity });
        }
    }, [active, runs]);
}

/** True while an Inertia visit to this page is under way, so the list can show its loading state. */
function useVisiting(): boolean {
    const [visiting, setVisiting] = useState(false);
    useEffect(() => {
        const off = [
            router.on('start', (e) => setVisiting(!e.detail.visit.only?.length)),
            router.on('finish', () => setVisiting(false)),
        ];
        return () => off.forEach((f) => f());
    }, []);
    return visiting;
}

/** SCR-BACKUP, Backup & pemulihan (docs/09 §7, §11): Owner only. Status, warnings, a manual backup and the copies. */
export default function Backup({ status, history, active, recovery }: Props) {
    const online = useOnline();
    const visiting = useVisiting();
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [fsa] = useState(() => findSavePicker() !== null);
    const [recoveryRefreshedAt, setRecoveryRefreshedAt] = useState<string>(() => new Date().toISOString());
    const fileInput = useRef<HTMLInputElement>(null);
    const checking = useRef<Run | null>(null);
    const form = useForm({ client_uuid: '' });
    const uuid = useRef('');

    const reload = useCallback(() => router.reload({ only: ONLY }), []);
    const refreshRecovery = useCallback((onDone?: () => void) => {
        router.reload({
            only: ['recovery'],
            onSuccess: () => setRecoveryRefreshedAt(new Date().toISOString()),
            onFinish: () => onDone?.(),
        });
    }, []);
    const copy = useCopy(reload);
    useFinishedToast(active, history.data);

    // Progress of a queued or running backup: the page refreshes itself until the worker is done.
    const polling = active !== null;
    useEffect(() => {
        if (!polling) return;
        let inFlight = false;
        const timer = window.setInterval(() => {
            if (document.hidden || inFlight) return;
            inFlight = true;
            router.reload({
                only: ONLY,
                onSuccess: () => setRecoveryRefreshedAt(new Date().toISOString()),
                onFinish: () => (inFlight = false),
            });
        }, POLL_MS);
        return () => window.clearInterval(timer);
    }, [polling]);

    const reason = blockedReason(status, active, online);
    const start = () => {
        if (form.processing || reason !== null) return;
        if (!uuid.current) uuid.current = newUuid();
        form.transform(() => ({ client_uuid: uuid.current }));
        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => (uuid.current = ''),
            onError: () => (uuid.current = ''),
        });
    };

    const pickFile = (run: Run) => {
        checking.current = run;
        fileInput.current?.click();
    };
    const fileChosen = (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        const run = checking.current;
        e.target.value = '';
        checking.current = null;
        if (file && run) copy.check(run, file);
    };

    const confirmRun = history.data.find((r) => r.uuid === copy.confirming) ?? null;
    const page = history.page;
    const pageLink = (target: number) => index.url({ query: target > 1 ? { page: String(target) } : {} });

    return (
        <PageBody width="reading">
            <Head title="Backup & pemulihan" />
            <PageHeader
                title="Backup & pemulihan"
                context="Salinan database terenkripsi, dibuat tiap malam dan atas permintaan."
                actions={
                    <div className="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-start">
                        <div className="grid gap-1 sm:justify-items-end">
                            <Button
                                type="button"
                                data-action="BKP-NOW"
                                disabled={form.processing || reason !== null}
                                onClick={start}
                                className="max-sm:h-12 max-sm:w-full"
                            >
                                {form.processing ? <Spinner /> : <DatabaseBackup aria-hidden />}
                                {form.processing ? 'Menyimpan…' : 'Buat backup sekarang'}
                            </Button>
                            {reason && <p className="text-caption text-muted-foreground">{reason}</p>}
                        </div>
                        <RecoveryStart
                            recovery={recovery}
                            blocked={active !== null ? 'Backup sedang berjalan. Tunggu sampai selesai.' : null}
                            refreshedAt={recoveryRefreshedAt}
                            onOpenRefresh={refreshRecovery}
                        />
                    </div>
                }
            />

            <FormAlert message={errors.form} />
            <Warnings summary={status} />
            <StatusStrip summary={status} />

            <h2 className="mb-2 text-base font-medium">Riwayat backup</h2>
            {copy.busy !== null && (
                <p className="text-caption mb-2 text-muted-foreground">
                    Tombol salinan lain nonaktif sampai proses yang berjalan selesai.
                </p>
            )}
            {visiting ? (
                <ListLoading />
            ) : history.data.length === 0 ? (
                <div className="rounded-[10px] border bg-background">
                    <ListEmpty message="Belum ada backup. Buat backup pertama setelah kunci backup diatur." />
                </div>
            ) : (
                <div className="overflow-hidden rounded-[10px] border bg-background">
                    <div
                        aria-hidden
                        className="hidden items-center gap-3 border-b bg-muted px-4 py-2 text-xs font-medium text-muted-foreground md:flex"
                    >
                        <span className="w-7 shrink-0 text-right">No.</span>
                        <div className={cn('flex-1', ROW_GRID)}>
                            <span>Tanggal dan waktu</span>
                            <span>Jenis</span>
                            <span>Ukuran</span>
                            <span>Hasil</span>
                        </div>
                    </div>
                    <ul className="divide-y" aria-label="Riwayat backup">
                        {history.data.map((run, i) => (
                            <RunRow
                                key={run.uuid}
                                run={run}
                                no={history.from + i}
                                people={history.people}
                                copy={{
                                    fsa,
                                    busy: copy.busy,
                                    progress: copy.progress,
                                    notice: copy.notice,
                                    online,
                                    onSave: copy.save,
                                    onDownload: copy.download,
                                    onCheck: pickFile,
                                    onConfirm: (r) => copy.setConfirming(r.uuid),
                                }}
                            />
                        ))}
                    </ul>
                </div>
            )}

            {history.last_page > 1 && (
                <nav aria-label="Halaman riwayat" className="mt-4 flex items-center justify-between gap-3">
                    {page > 1 ? (
                        <Button asChild variant="outline" size="sm">
                            <Link href={pageLink(page - 1)} data-action="ADM-BACKUP" preserveScroll>
                                Sebelumnya
                            </Link>
                        </Button>
                    ) : (
                        <span />
                    )}
                    <span className="tabular text-sm text-muted-foreground">
                        Halaman {page} dari {history.last_page}
                    </span>
                    {page < history.last_page ? (
                        <Button asChild variant="outline" size="sm">
                            <Link href={pageLink(page + 1)} data-action="ADM-BACKUP" preserveScroll>
                                Berikutnya
                            </Link>
                        </Button>
                    ) : (
                        <span />
                    )}
                </nav>
            )}

            <input
                ref={fileInput}
                type="file"
                accept=".klb"
                hidden
                data-action="BKP-CHECK"
                aria-label="Pilih berkas backup dari drive"
                onChange={fileChosen}
            />

            {confirmRun && (
                <ConfirmExternalDialog
                    key={confirmRun.uuid}
                    busy={copy.busy?.action === 'confirm'}
                    onClose={() => copy.setConfirming(null)}
                    onConfirm={(label) => copy.confirm(confirmRun, label)}
                />
            )}
        </PageBody>
    );
}

Backup.layout = { title: 'Backup & pemulihan' };
