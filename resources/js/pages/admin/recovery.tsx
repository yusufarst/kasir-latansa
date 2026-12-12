import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArchiveRestore, CircleAlert, CircleCheck, FlaskConical, Info, LoaderCircle } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { Field } from '@/components/app/field';
import { FormAlert } from '@/components/app/form-alert';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { RecoverySteps } from '@/components/backup/recovery-steps';
import { LostSummary, PackageSummary, ResultSummary } from '@/components/backup/recovery-summary';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { formatBytes } from '@/lib/backup';
import { formatDateCompact, formatTimeSeconds } from '@/lib/format';
import {
    headline,
    isWorking,
    MODE_LABELS,
    originSigned,
    PASSWORD_WINDOW_SECONDS,
    PHRASE,
    phraseMatches,
    type RecoveryRequest,
} from '@/lib/recovery';
import { newUuid } from '@/lib/uuid';
import { index as backupIndex } from '@/routes/admin/backup';
import { cancel as cancelRoute, confirm as confirmRoute } from '@/routes/admin/recovery';

type Props = { recovery: RecoveryRequest; password_confirmed_for: number };

const POLL_MS = 2000;
const ONLY = ['recovery', 'password_confirmed_for'];

const stamp = (iso: string | null) => (iso ? `${formatDateCompact(iso)} ${formatTimeSeconds(iso)} WIB` : '-');

/** Keeps asking the server for progress while the worker has the request (the page itself never decides anything). */
function usePolling(active: boolean): void {
    useEffect(() => {
        if (!active) return;
        let inFlight = false;
        const timer = window.setInterval(() => {
            if (document.hidden || inFlight) return;
            inFlight = true;
            router.reload({ only: ONLY, onFinish: () => (inFlight = false) });
        }, POLL_MS);
        return () => window.clearInterval(timer);
    }, [active]);
}

/** Says so when a request this page was watching ends (RCV-DRILL ok: "Uji pemulihan lulus."). */
function useEndedToast(request: RecoveryRequest): void {
    const before = useRef(request.status);
    useEffect(() => {
        const was = before.current;
        before.current = request.status;
        if (was === request.status || !isWorking(was)) return;
        if (request.status === 'COMPLETED') {
            toast.success(
                request.mode === 'drill' ? `Uji pemulihan lulus. ${stamp(request.finished_at)}` : 'Pemulihan selesai.',
            );
        } else if (request.status === 'FAILED') {
            toast.error(request.failure?.message ?? 'Pemulihan gagal.', { duration: Infinity });
        }
    }, [request]);
}

/** RCV-CONFIRM: the last look before the data is replaced; the word PULIHKAN must be typed exactly. */
function ConfirmRestoreDialog({
    request,
    passwordFresh,
    acceptOrigin,
    onClose,
}: {
    request: RecoveryRequest;
    passwordFresh: boolean;
    acceptOrigin: boolean;
    onClose: () => void;
}) {
    const online = useOnline();
    const form = useForm({ client_uuid: '', phrase: '' });
    const uuid = useRef('');
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const ready = phraseMatches(form.data.phrase) && online && !form.processing;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!ready) return;
        if (!uuid.current) uuid.current = newUuid();
        form.transform((data) => ({ ...data, client_uuid: uuid.current, accept_origin: acceptOrigin }));
        form.post(confirmRoute.url({ request: request.uuid }), {
            preserveScroll: true,
            onSuccess: () => (uuid.current = ''),
            onError: () => (uuid.current = ''),
        });
    };

    return (
        <ResponsiveDialog
            open
            onOpenChange={(open) => !open && onClose()}
            title="Pulihkan data sekarang?"
            description="Data yang dipakai sekarang diganti dengan isi backup ini. Aplikasi tidak bisa dipakai sampai pemulihan selesai."
            busy={form.processing}
            footer={
                <>
                    <Button
                        type="button"
                        variant="outline"
                        data-action="RCV-CONFIRM"
                        disabled={form.processing}
                        onClick={onClose}
                    >
                        Kembali
                    </Button>
                    <Button
                        type="submit"
                        form="recovery-confirm"
                        variant="destructive"
                        data-action="RCV-CONFIRM"
                        disabled={!ready}
                    >
                        {form.processing && <Spinner />}
                        {form.processing ? 'Memulai…' : 'Pulihkan sekarang'}
                    </Button>
                </>
            }
        >
            <form id="recovery-confirm" onSubmit={submit} noValidate className="grid gap-4">
                <ul className="text-caption grid gap-1 text-muted-foreground">
                    <li>Backup baru dibuat dulu, sebelum data diganti.</li>
                    <li>Database dan berkas lama tidak dihapus; keduanya disimpan.</li>
                    <li>Semua pengguna perlu masuk lagi setelah selesai.</li>
                </ul>
                <FormAlert message={errors.form ?? errors.accept_origin} />
                <Field
                    label={`Ketik ${PHRASE} untuk melanjutkan`}
                    error={form.errors.phrase}
                    helper={
                        passwordFresh
                            ? 'Kata sandi Anda sudah dikonfirmasi.'
                            : 'Kata sandi Anda diminta lagi sebelum pemulihan dimulai.'
                    }
                >
                    <Input
                        name="phrase"
                        data-action="RCV-CONFIRM"
                        value={form.data.phrase}
                        onChange={(e) => form.setData('phrase', e.target.value)}
                        autoComplete="off"
                        autoCapitalize="characters"
                        spellCheck={false}
                        autoFocus
                    />
                </Field>
                {!online && <p className="text-caption text-muted-foreground">Menunggu koneksi.</p>}
            </form>
        </ResponsiveDialog>
    );
}

/** SCR-RECOVERY, Pemulihan data (docs/09 §9, §9.1): Owner only. Summary, what is lost, confirmation and progress. */
export default function Recovery({ recovery, password_confirmed_for }: Props) {
    const online = useOnline();
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [confirming, setConfirming] = useState(false);
    const [acceptOrigin, setAcceptOrigin] = useState(false);
    const unsigned = recovery.summary !== null && !originSigned(recovery.summary);
    const originOk = !unsigned || acceptOrigin;
    const working = isWorking(recovery.status);
    const restore = recovery.mode === 'restore';
    const drillForm = useForm({ client_uuid: '' });
    const cancelForm = useForm({ client_uuid: '' });
    const drillUuid = useRef('');
    const cancelUuid = useRef('');

    usePolling(working);
    useEndedToast(recovery);

    const startDrill = () => {
        if (drillForm.processing || !online) return;
        if (!drillUuid.current) drillUuid.current = newUuid();
        drillForm.transform(() => ({ client_uuid: drillUuid.current, accept_origin: acceptOrigin }));
        drillForm.post(confirmRoute.url({ request: recovery.uuid }), {
            preserveScroll: true,
            onSuccess: () => (drillUuid.current = ''),
            onError: () => (drillUuid.current = ''),
        });
    };
    const cancel = () => {
        if (cancelForm.processing || !online) return;
        if (!cancelUuid.current) cancelUuid.current = newUuid();
        cancelForm.transform(() => ({ client_uuid: cancelUuid.current }));
        cancelForm.post(cancelRoute.url({ request: recovery.uuid }), {
            onError: () => (cancelUuid.current = ''),
        });
    };

    const ended =
        recovery.status === 'COMPLETED' ||
        recovery.status === 'FAILED' ||
        recovery.status === 'CANCELLED' ||
        recovery.status === 'EXPIRED';
    const passwordFresh = password_confirmed_for > 0;
    const busy = drillForm.processing || cancelForm.processing;

    return (
        <PageBody width="reading">
            <Head title="Pemulihan data" />
            <PageHeader
                title={`Pemulihan data: ${MODE_LABELS[recovery.mode]}`}
                context={
                    recovery.source ? (
                        <>
                            <span className="break-all">{recovery.source.label}</span>
                            {recovery.source.size !== null && <> · {formatBytes(recovery.source.size)}</>}
                        </>
                    ) : undefined
                }
            />

            <FormAlert message={errors.form} />

            <Alert
                role="status"
                aria-live="polite"
                className={
                    recovery.status === 'FAILED'
                        ? 'mb-4 border-destructive/40 bg-destructive-tint text-destructive'
                        : recovery.status === 'COMPLETED'
                          ? 'mb-4 border-success/30 bg-success-tint text-success'
                          : 'mb-4'
                }
            >
                {working ? (
                    <LoaderCircle aria-hidden className="motion-safe:animate-spin" />
                ) : recovery.status === 'COMPLETED' ? (
                    <CircleCheck aria-hidden />
                ) : recovery.status === 'FAILED' ? (
                    <CircleAlert aria-hidden />
                ) : (
                    <Info aria-hidden />
                )}
                <div className="col-start-2 text-sm font-medium">{headline(recovery)}</div>
                {recovery.failure && <div className="col-start-2 mt-1 text-sm">{recovery.failure.message}</div>}
            </Alert>

            {(recovery.status === 'QUEUED' || recovery.status === 'VALIDATING') && (
                <p className="mb-4 text-sm text-muted-foreground">
                    Paket dibuka dan diperiksa di server. Ini bisa memakan waktu beberapa menit untuk paket yang besar.
                </p>
            )}

            {recovery.status === 'VALIDATED' && recovery.summary && (
                <div className="mb-4 grid gap-4">
                    <PackageSummary summary={recovery.summary} />
                    <LostSummary summary={recovery.summary} restore={restore} />
                    {unsigned && (
                        <Alert
                            role="status"
                            className="border-warning/40 bg-warning-tint text-warning"
                            data-testid="origin-notice"
                        >
                            <CircleAlert aria-hidden />
                            <div className="col-start-2 grid gap-2 text-sm">
                                <p className="font-medium">Backup ini tidak bertanda tangan instalasi ini.</p>
                                <p className="text-foreground">
                                    Backup lama, atau backup dari server lain, tidak membawa tanda tangan aplikasi ini.
                                    Lanjutkan hanya bila Anda yakin berkas ini berasal dari toko Anda sendiri.
                                </p>
                                <label className="flex min-h-11 items-start gap-3 text-foreground">
                                    <Checkbox
                                        data-action={restore ? 'RCV-CONFIRM' : 'RCV-DRILL'}
                                        name="accept_origin"
                                        checked={acceptOrigin}
                                        onCheckedChange={(v) => setAcceptOrigin(v === true)}
                                        className="mt-0.5 size-5"
                                    />
                                    Saya memastikan backup ini berasal dari toko ini
                                </label>
                                {errors.accept_origin && <p className="text-destructive">{errors.accept_origin}</p>}
                            </div>
                        </Alert>
                    )}
                    <p className="text-caption text-muted-foreground">
                        Permintaan ini berlaku sampai {stamp(recovery.expires_at)}.
                    </p>
                </div>
            )}

            {(recovery.status === 'CONFIRMED' || recovery.status === 'RUNNING') && (
                <div className="mb-4 grid gap-3">
                    <RecoverySteps steps={recovery.steps} />
                    {restore && (
                        <p className="text-caption text-muted-foreground">
                            Aplikasi segera menampilkan halaman proses. Jangan tutup halaman sampai selesai.
                        </p>
                    )}
                </div>
            )}

            {recovery.status === 'COMPLETED' && (
                <div className="mb-4">
                    <ResultSummary request={recovery} />
                    {!restore && recovery.finished_at && (
                        <p className="text-caption mt-3 text-muted-foreground">
                            Selesai {stamp(recovery.finished_at)}.
                        </p>
                    )}
                    {restore && <p className="mt-3 text-sm">Bila diminta, masuk lagi dengan akun Anda.</p>}
                </div>
            )}

            <div className="flex flex-col-reverse gap-2 sm:flex-row sm:flex-wrap sm:items-center">
                {recovery.can_cancel && (
                    <Button
                        type="button"
                        variant="outline"
                        data-action="RCV-CANCEL"
                        disabled={busy || !online}
                        onClick={cancel}
                        className="max-sm:h-12"
                    >
                        {cancelForm.processing && <Spinner />}
                        Batalkan
                    </Button>
                )}
                {recovery.can_confirm && !restore && (
                    <Button
                        type="button"
                        data-action="RCV-DRILL"
                        disabled={busy || !online || !originOk}
                        onClick={startDrill}
                        className="max-sm:h-12"
                    >
                        {drillForm.processing ? <Spinner /> : <FlaskConical aria-hidden />}
                        {drillForm.processing ? 'Memulai…' : 'Mulai uji pemulihan'}
                    </Button>
                )}
                {recovery.can_confirm && restore && (
                    <Button
                        type="button"
                        variant="destructive"
                        data-action="RCV-CONFIRM"
                        disabled={busy || !online || !originOk}
                        onClick={() => setConfirming(true)}
                        className="max-sm:h-12"
                    >
                        <ArchiveRestore aria-hidden />
                        Pulihkan sekarang
                    </Button>
                )}
                {ended && (
                    <Button
                        asChild
                        variant={recovery.status === 'COMPLETED' ? 'outline' : 'default'}
                        className="max-sm:h-12"
                    >
                        <Link href={backupIndex.url()} data-action="ADM-BACKUP">
                            Kembali ke Backup & pemulihan
                        </Link>
                    </Button>
                )}
            </div>
            {!online && <p className="text-caption mt-2 text-muted-foreground">Menunggu koneksi.</p>}
            {recovery.can_confirm && restore && (
                <p className="text-caption mt-2 text-muted-foreground">
                    {passwordFresh
                        ? `Kata sandi sudah dikonfirmasi; berlaku ${Math.ceil(Math.min(password_confirmed_for, PASSWORD_WINDOW_SECONDS) / 60)} menit lagi.`
                        : 'Kata sandi Anda diminta lagi sebelum pemulihan dimulai.'}
                </p>
            )}

            {confirming && recovery.can_confirm && restore && (
                <ConfirmRestoreDialog
                    request={recovery}
                    passwordFresh={passwordFresh}
                    acceptOrigin={acceptOrigin}
                    onClose={() => setConfirming(false)}
                />
            )}
        </PageBody>
    );
}

Recovery.layout = { title: 'Pemulihan data' };
