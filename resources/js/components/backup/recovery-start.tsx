import { router, useForm, usePage } from '@inertiajs/react';
import { ArchiveRestore, FileUp, HardDrive, Package } from 'lucide-react';
import { type ChangeEvent, type FormEvent, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

import { Field } from '@/components/app/field';
import { FormAlert } from '@/components/app/form-alert';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { formatBytes, KIND_LABELS, type Run } from '@/lib/backup';
import { formatDateCompact, formatTimeSeconds } from '@/lib/format';
import { HttpError } from '@/lib/http';
import { UPLOAD_MESSAGES, uploadPackage, type UploadProgress, validateFile } from '@/lib/package-upload';
import { browserUploadApi, resumeStore } from '@/lib/package-upload-api';
import {
    allSources,
    formatCodeInput,
    MODE_HELP,
    MODE_LABELS,
    type Mode,
    openBlockedReason,
    type RecoverySource,
    type StartForm,
    startBlockedReason,
    uploadSource,
} from '@/lib/recovery';
import { newUuid } from '@/lib/uuid';
import { store } from '@/routes/admin/recovery';

const stamp = (iso: string | null) => (iso ? `${formatDateCompact(iso)} ${formatTimeSeconds(iso)} WIB` : null);

type UploadView =
    | { phase: 'idle' }
    | { phase: 'sending'; done: number; total: number; name: string }
    | { phase: 'error'; message: string };

function uploadFailure(e: unknown): string {
    if (e instanceof DOMException && e.name === 'AbortError') return UPLOAD_MESSAGES.cancelled;
    if (e instanceof HttpError && e.status > 0 && e.status < 500) return e.body?.message ?? UPLOAD_MESSAGES.desync;
    return UPLOAD_MESSAGES.lost;
}

function SourceRow({ source, checked, onSelect }: { source: RecoverySource; checked: boolean; onSelect: () => void }) {
    const kind = source.kind ? (KIND_LABELS[source.kind as Run['kind']] ?? source.kind) : null;
    const when = stamp(source.created_at);
    return (
        <label
            data-compact-ok
            className="flex min-h-11 cursor-pointer items-start gap-3 rounded-md border bg-background p-3 text-sm has-[:checked]:border-primary has-[:checked]:bg-accent has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring"
        >
            <input
                type="radio"
                name="source"
                data-action="RCV-START"
                checked={checked}
                onChange={onSelect}
                className="mt-0.5 size-5 shrink-0 accent-[var(--primary)]"
            />
            <span className="grid min-w-0 gap-0.5">
                <span className="flex items-center gap-1.5 font-medium">
                    {source.type === 'upload' ? (
                        <HardDrive aria-hidden className="size-4 shrink-0" />
                    ) : (
                        <Package aria-hidden className="size-4 shrink-0" />
                    )}
                    <span className="break-all">{source.label}</span>
                </span>
                <span className="text-caption tabular text-muted-foreground">
                    {[
                        when,
                        kind,
                        source.size !== null ? formatBytes(source.size) : null,
                        source.type === 'upload' ? 'dari drive' : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </span>
            </span>
        </label>
    );
}

/** BKP-UPLOAD: the progress of a package being sent from a drive, with the way out. */
function UploadProgressBar({
    view,
    onCancel,
}: {
    view: Extract<UploadView, { phase: 'sending' }>;
    onCancel: () => void;
}) {
    const percent = view.total === 0 ? 0 : Math.min(100, Math.floor((view.done / view.total) * 100));
    return (
        <div className="grid gap-2 rounded-md border bg-muted p-3 text-sm" role="status" aria-live="polite">
            <div className="flex items-center justify-between gap-3">
                <span className="font-medium break-all">Mengirim {view.name}…</span>
                <span className="tabular shrink-0">{percent}%</span>
            </div>
            <div
                role="progressbar"
                aria-label="Kemajuan pengiriman berkas"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={percent}
                className="h-2 overflow-hidden rounded-full bg-background"
            >
                <div
                    className="h-full bg-primary transition-[width] duration-[var(--dur-fast)]"
                    style={{ width: `${percent}%` }}
                />
            </div>
            <div className="flex items-center justify-between gap-3">
                <span className="text-caption tabular text-muted-foreground">
                    {formatBytes(view.done)} dari {formatBytes(view.total)}
                </span>
                <Button type="button" variant="outline" size="sm" data-action="BKP-UPLOAD" onClick={onCancel}>
                    Batalkan pengiriman
                </Button>
            </div>
        </div>
    );
}

function StartDialog({
    recovery,
    reloading,
    refreshedAt,
    onClose,
}: {
    recovery: StartForm;
    reloading: boolean;
    refreshedAt: string | null;
    onClose: () => void;
}) {
    const online = useOnline();
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const form = useForm({ client_uuid: '', mode: 'drill', source_type: '', source: '', code: '' });
    const uuid = useRef('');
    const fileInput = useRef<HTMLInputElement>(null);
    const controller = useRef<AbortController | null>(null);
    const [added, setAdded] = useState<RecoverySource[]>([]);
    const [chosen, setChosen] = useState<string | null>(null);
    const [mode, setMode] = useState<Mode>('drill');
    const [code, setCode] = useState('');
    const [upload, setUpload] = useState<UploadView>({ phase: 'idle' });

    const sources = useMemo(() => allSources(recovery, added), [recovery, added]);
    const selected = sources.find((s) => `${s.type}:${s.uuid}` === chosen) ?? null;
    const sending = upload.phase === 'sending';
    const blocked = startBlockedReason({ online, sourceChosen: selected !== null, code, processing: form.processing });

    // Leaving the dialog stops a transfer in flight; the server keeps what arrived, so choosing the file again resumes.
    useEffect(() => () => controller.current?.abort(), []);

    const pick = (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (!file) return;
        const problem = validateFile(file, recovery.upload.max_bytes);
        if (problem) {
            setUpload({ phase: 'error', message: problem });
            return;
        }
        const abort = new AbortController();
        controller.current = abort;
        setUpload({ phase: 'sending', done: 0, total: file.size, name: file.name });
        uploadPackage(
            file,
            { api: browserUploadApi, store: resumeStore(), newUuid },
            {
                signal: abort.signal,
                onProgress: (p: UploadProgress) =>
                    setUpload({ phase: 'sending', done: p.done, total: p.total, name: file.name }),
            },
        )
            .then((state) => {
                const source = uploadSource(state);
                setAdded((list) => [source, ...list.filter((s) => s.uuid !== source.uuid)]);
                setChosen(`upload:${source.uuid}`);
                setUpload({ phase: 'idle' });
                toast.success('Berkas siap dipakai.');
            })
            .catch((e: unknown) => setUpload({ phase: 'error', message: uploadFailure(e) }));
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (blocked !== null || selected === null) return;
        if (!uuid.current) uuid.current = newUuid();
        // The code is posted once and kept nowhere on the page afterwards; the server never sends it back.
        form.transform(() => ({
            client_uuid: uuid.current,
            mode,
            source_type: selected.type,
            source: selected.uuid,
            code: formatCodeInput(code),
        }));
        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => (uuid.current = ''),
            onError: () => (uuid.current = ''),
        });
    };

    const drillAt = stamp(recovery.last_drill_at);

    return (
        <ResponsiveDialog
            open
            onOpenChange={(open) => !open && onClose()}
            title="Pulihkan dari backup"
            description="Pilih backup, jenis pemulihan dan masukkan kode pemulihan dari kertas Anda."
            busy={form.processing}
            footer={
                <>
                    <Button
                        type="button"
                        variant="outline"
                        data-action="RCV-START"
                        disabled={form.processing}
                        onClick={onClose}
                    >
                        Tutup
                    </Button>
                    <Button
                        type="submit"
                        form="recovery-start"
                        data-action="RCV-START"
                        disabled={blocked !== null || sending}
                    >
                        {form.processing && <Spinner />}
                        {form.processing ? 'Memeriksa…' : 'Periksa backup'}
                    </Button>
                </>
            }
        >
            <form id="recovery-start" onSubmit={submit} noValidate className="grid gap-5">
                <FormAlert message={errors.form} />

                <fieldset className="grid gap-2">
                    <legend className="mb-1 text-sm font-medium">Backup yang dipulihkan</legend>
                    <div className="text-caption flex flex-wrap items-center justify-between gap-2 text-muted-foreground">
                        <span>{refreshedAt ? `Daftar diperbarui ${stamp(refreshedAt)}.` : null}</span>
                        {reloading && (
                            <span role="status" aria-live="polite" className="inline-flex items-center gap-1.5">
                                <Spinner /> Memperbarui daftar paket…
                            </span>
                        )}
                    </div>
                    {sources.length === 0 ? (
                        <p className="rounded-md border border-dashed p-3 text-sm text-muted-foreground">
                            Belum ada backup terverifikasi di server. Pilih berkas dari drive.
                        </p>
                    ) : (
                        sources.map((s) => (
                            <SourceRow
                                key={`${s.type}:${s.uuid}`}
                                source={s}
                                checked={chosen === `${s.type}:${s.uuid}`}
                                onSelect={() => setChosen(`${s.type}:${s.uuid}`)}
                            />
                        ))
                    )}
                    {form.errors.source && <p className="text-caption text-destructive">{form.errors.source}</p>}

                    {upload.phase === 'sending' ? (
                        <UploadProgressBar view={upload} onCancel={() => controller.current?.abort()} />
                    ) : (
                        <div className="grid gap-1">
                            <Button
                                type="button"
                                variant="outline"
                                data-action="BKP-UPLOAD"
                                disabled={!online || form.processing}
                                onClick={() => fileInput.current?.click()}
                                className="max-sm:h-12"
                            >
                                <FileUp aria-hidden />
                                Pilih berkas dari drive
                            </Button>
                            {upload.phase === 'error' && (
                                <p role="alert" className="text-caption text-destructive">
                                    {upload.message}
                                </p>
                            )}
                            <p className="text-caption text-muted-foreground">
                                Berkas .klb sampai {formatBytes(recovery.upload.max_bytes)}. Pengiriman bisa dilanjutkan
                                bila terputus.
                            </p>
                        </div>
                    )}
                    <input
                        ref={fileInput}
                        type="file"
                        accept=".klb"
                        hidden
                        data-action="BKP-UPLOAD"
                        aria-label="Pilih berkas backup dari drive"
                        onChange={pick}
                    />
                </fieldset>

                <fieldset className="grid gap-2">
                    <legend className="mb-1 text-sm font-medium">Jenis pemulihan</legend>
                    {(['drill', 'restore'] as const).map((m) => (
                        <label
                            key={m}
                            data-compact-ok
                            className="flex min-h-11 cursor-pointer items-start gap-3 rounded-md border bg-background p-3 text-sm has-[:checked]:border-primary has-[:checked]:bg-accent has-[:focus-visible]:ring-2 has-[:focus-visible]:ring-ring"
                        >
                            <input
                                type="radio"
                                name="mode"
                                data-action="RCV-START"
                                checked={mode === m}
                                onChange={() => setMode(m)}
                                className="mt-0.5 size-5 shrink-0 accent-[var(--primary)]"
                            />
                            <span className="grid gap-0.5">
                                <span className="font-medium">{MODE_LABELS[m]}</span>
                                <span className="text-caption text-muted-foreground">{MODE_HELP[m]}</span>
                            </span>
                        </label>
                    ))}
                    <p className="text-caption text-muted-foreground">
                        {drillAt
                            ? `Uji pemulihan terakhir yang lulus: ${drillAt}.`
                            : 'Uji pemulihan belum pernah dijalankan.'}
                    </p>
                </fieldset>

                <Field
                    label="Kode pemulihan"
                    error={form.errors.code}
                    helper="24 huruf dan angka di kertas Anda, dalam enam kelompok. Kode dipakai sekali dan tidak disimpan."
                >
                    <PasswordInput
                        action="RCV-START"
                        name="recovery-secret"
                        value={code}
                        onChange={(e) => setCode(formatCodeInput(e.target.value))}
                        autoComplete="off"
                        autoCapitalize="characters"
                        spellCheck={false}
                        inputMode="text"
                        className="font-mono"
                    />
                </Field>

                {!recovery.password_recent && (
                    <p className="text-caption text-muted-foreground">
                        Kata sandi Anda diminta lagi saat backup diperiksa; setelah itu Anda kembali ke halaman ini dan
                        menekan Periksa backup sekali lagi.
                    </p>
                )}
                {blocked && !form.processing && <p className="text-caption text-muted-foreground">{blocked}</p>}
            </form>
        </ResponsiveDialog>
    );
}

/**
 * RCV-OPEN and the form behind it (RCV-START, BKP-UPLOAD): "Pulihkan dari backup" on SCR-BACKUP. It is given
 * what RecoveryView::startForm() says; `blocked` is a reason from the page (a backup is queued or running),
 * which the page knows and this component does not.
 */
export function RecoveryStart({
    recovery,
    blocked = null,
    refreshedAt = null,
    onOpenRefresh,
}: {
    recovery: StartForm;
    blocked?: string | null;
    refreshedAt?: string | null;
    onOpenRefresh?: (onDone?: () => void) => void;
}) {
    const online = useOnline();
    const [open, setOpen] = useState(false);
    const [reloading, setReloading] = useState(false);
    const [localRefreshedAt, setLocalRefreshedAt] = useState<string>(() => new Date().toISOString());
    const reason = openBlockedReason({ online, blocked, form: recovery });

    const openDialog = () => {
        setOpen(true);
        setReloading(true);
        if (onOpenRefresh) {
            onOpenRefresh(() => setReloading(false));
        } else {
            router.reload({
                only: ['recovery'],
                onSuccess: () => setLocalRefreshedAt(new Date().toISOString()),
                onFinish: () => setReloading(false),
            });
        }
    };

    return (
        <div className="grid gap-1 sm:justify-items-end">
            <Button
                type="button"
                variant="outline"
                data-action="RCV-OPEN"
                disabled={reason !== null}
                onClick={openDialog}
                className="max-sm:h-12 max-sm:w-full"
            >
                <ArchiveRestore aria-hidden />
                Pulihkan dari backup
            </Button>
            {reason && <p className="text-caption text-muted-foreground">{reason}</p>}
            {open && (
                <StartDialog
                    recovery={recovery}
                    reloading={reloading}
                    refreshedAt={refreshedAt ?? localRefreshedAt}
                    onClose={() => setOpen(false)}
                />
            )}
        </div>
    );
}
