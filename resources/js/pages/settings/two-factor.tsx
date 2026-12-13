import { Head, Link, router, usePage } from '@inertiajs/react';
import { CircleAlert } from 'lucide-react';
import { type FormEvent, useEffect, useState } from 'react';

import { AccountTabs } from '@/components/app/account-tabs';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import InputError from '@/components/input-error';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { HttpError, getJson, requestJson } from '@/lib/http';
import { confirm, disable, enable, qrCode, recoveryCodes, regenerateRecoveryCodes, show } from '@/routes/two-factor';

/** `required`: the Owner must use 2FA (D-10, KASIR_OWNER_2FA); it cannot be turned off. */
type Props = { enabled: boolean; pending: boolean; required: boolean };

/** Failure of a JSON call: 423 means the password confirmation expired (Fortify's password.confirm gate). */
function failure(e: unknown): 'expired' | 'failed' {
    return e instanceof HttpError && e.status === 423 ? 'expired' : 'failed';
}

function ExpiredNotice() {
    return (
        <Alert variant="destructive" className="border-destructive/30 bg-destructive-tint text-destructive">
            <CircleAlert aria-hidden />
            <div className="col-start-2 grid gap-2 text-sm">
                <p>Konfirmasi kata sandi sudah kedaluwarsa. Muat ulang halaman.</p>
                <Button asChild variant="outline" size="sm" className="w-fit">
                    <Link href={show.url()} data-action="ACC-NAV-2FA">
                        Muat ulang
                    </Link>
                </Button>
            </div>
        </Alert>
    );
}

function FailedNotice({ message }: { message: string }) {
    return <InputError message={message} />;
}

/** QR code and the confirmation form while the secret is created but not yet confirmed (ACC-2FA-ENABLE). */
function PendingSetup() {
    const errors = usePage().props.errors as Record<string, unknown>;
    const bag = errors.confirmTwoFactorAuthentication as { code?: string } | undefined;
    const [svg, setSvg] = useState<string | null>(null);
    const [problem, setProblem] = useState<'expired' | 'failed' | null>(null);
    const [code, setCode] = useState('');
    const [busy, setBusy] = useState(false);
    const [rejected, setRejected] = useState(false);
    const invalid = rejected || Boolean(bag?.code) || Boolean(errors.code);

    useEffect(() => {
        const ctl = new AbortController();
        getJson<{ svg: string; url: string }>(qrCode.url(), ctl.signal)
            .then((r) => setSvg(r.data.svg))
            .catch((e: unknown) => {
                if (e instanceof DOMException && e.name === 'AbortError') return;
                setProblem(failure(e));
            });
        return () => ctl.abort();
    }, []);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        router.post(
            confirm.url(),
            { code },
            {
                preserveScroll: true,
                errorBag: 'confirmTwoFactorAuthentication',
                onStart: () => {
                    setBusy(true);
                    setRejected(false);
                },
                onError: () => {
                    setRejected(true);
                    setCode('');
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <div className="grid gap-5">
            <p className="text-sm">Pindai kode QR dengan aplikasi autentikator, lalu masukkan kode 6 digit.</p>
            {problem === 'expired' && <ExpiredNotice />}
            {problem === 'failed' && <FailedNotice message="Kode QR gagal dimuat. Muat ulang halaman." />}
            {svg && (
                <div
                    aria-label="Kode QR autentikator"
                    role="img"
                    className="w-fit max-w-full overflow-hidden rounded-[10px] border bg-white p-3 [&>svg]:size-48"
                    dangerouslySetInnerHTML={{ __html: svg }}
                />
            )}
            <form onSubmit={submit} noValidate className="grid gap-1.5" data-action="ACC-2FA-ENABLE">
                <label htmlFor="twofactor-code" className="text-sm font-medium">
                    Kode
                </label>
                <Input
                    id="twofactor-code"
                    name="code"
                    data-action="ACC-2FA-ENABLE"
                    inputMode="numeric"
                    autoComplete="one-time-code"
                    maxLength={6}
                    value={code}
                    aria-invalid={invalid ? true : undefined}
                    aria-describedby={invalid ? 'twofactor-code-err' : undefined}
                    onChange={(e) => setCode(e.target.value.replace(/\D/g, '').slice(0, 6))}
                />
                <InputError id="twofactor-code-err" message={invalid ? 'Kode tidak valid.' : undefined} />
                <div className="mt-3">
                    <Button
                        type="submit"
                        data-action="ACC-2FA-ENABLE"
                        disabled={busy || code.length !== 6}
                        className="w-full sm:w-auto"
                    >
                        {busy && <Spinner />}
                        {busy ? 'Memproses…' : 'Konfirmasi'}
                    </Button>
                </div>
            </form>
        </div>
    );
}

/** Recovery codes (ACC-2FA-CODES) and turning 2FA off (ACC-2FA-DISABLE). */
function EnabledPanel({ required }: { required: boolean }) {
    const [codes, setCodes] = useState<string[] | null>(null);
    const [busy, setBusy] = useState(false);
    const [problem, setProblem] = useState<'expired' | 'failed' | null>(null);
    const [confirmOff, setConfirmOff] = useState(false);
    const [disabling, setDisabling] = useState(false);

    const load = async () => {
        setBusy(true);
        setProblem(null);
        try {
            const r = await getJson<string[]>(recoveryCodes.url());
            setCodes(r.data);
        } catch (e) {
            setProblem(failure(e));
        } finally {
            setBusy(false);
        }
    };

    const regenerate = async () => {
        setBusy(true);
        setProblem(null);
        try {
            await requestJson('POST', regenerateRecoveryCodes.url());
            const r = await getJson<string[]>(recoveryCodes.url());
            setCodes(r.data);
        } catch (e) {
            setProblem(failure(e));
        } finally {
            setBusy(false);
        }
    };

    const turnOff = () => {
        router.delete(disable.url(), {
            preserveScroll: true,
            onStart: () => setDisabling(true),
            onFinish: () => {
                setDisabling(false);
                setConfirmOff(false);
            },
        });
    };

    return (
        <div className="grid gap-5">
            <div className="flex items-center gap-2">
                <Badge className="border-transparent bg-success-tint text-success">Aktif</Badge>
                <p className="text-sm font-medium">Verifikasi dua langkah aktif.</p>
            </div>

            {problem === 'expired' && <ExpiredNotice />}
            {problem === 'failed' && <FailedNotice message="Terjadi kesalahan. Coba lagi." />}

            {codes && (
                <section aria-labelledby="recovery-title" className="grid gap-3 rounded-[10px] border bg-muted/40 p-4">
                    <h2 id="recovery-title" className="text-base font-semibold">
                        Kode pemulihan
                    </h2>
                    <ul className="grid grid-cols-1 gap-2 font-mono text-sm sm:grid-cols-2">
                        {codes.map((c) => (
                            <li key={c} className="rounded-md border bg-background px-3 py-2 select-all">
                                {c}
                            </li>
                        ))}
                    </ul>
                    <p className="text-caption text-muted-foreground">
                        Simpan kode ini di tempat aman. Setiap kode hanya bisa dipakai sekali.
                    </p>
                </section>
            )}

            <div className="flex flex-col gap-2 sm:flex-row">
                {!codes ? (
                    <Button
                        type="button"
                        variant="outline"
                        data-action="ACC-2FA-CODES"
                        disabled={busy}
                        onClick={() => void load()}
                    >
                        {busy && <Spinner />}
                        Lihat kode pemulihan
                    </Button>
                ) : (
                    <Button
                        type="button"
                        variant="outline"
                        data-action="ACC-2FA-CODES"
                        disabled={busy}
                        onClick={() => void regenerate()}
                    >
                        {busy && <Spinner />}
                        Buat ulang
                    </Button>
                )}
                {!required && (
                    <Button
                        type="button"
                        variant="outline"
                        data-action="ACC-2FA-DISABLE"
                        className="border-destructive text-destructive"
                        onClick={() => setConfirmOff(true)}
                    >
                        Nonaktifkan
                    </Button>
                )}
            </div>
            {required && (
                <p className="text-caption text-muted-foreground">
                    Owner wajib memakai verifikasi dua langkah, jadi verifikasi ini tidak bisa dinonaktifkan.
                </p>
            )}

            <ResponsiveDialog
                open={confirmOff}
                onOpenChange={setConfirmOff}
                title="Nonaktifkan verifikasi dua langkah?"
                description="Masuk hanya memakai kata sandi lagi."
                busy={disabling}
                footer={
                    <>
                        <Button
                            type="button"
                            variant="outline"
                            data-action="ACC-2FA-DISABLE"
                            disabled={disabling}
                            onClick={() => setConfirmOff(false)}
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            data-action="ACC-2FA-DISABLE"
                            disabled={disabling}
                            onClick={turnOff}
                        >
                            {disabling && <Spinner />}
                            Nonaktifkan
                        </Button>
                    </>
                }
            >
                {null}
            </ResponsiveDialog>
        </div>
    );
}

/** SCR-ACCOUNT, Keamanan: two-factor authentication for Owner and Admin Operasional (D-10). */
export default function TwoFactorPage({ enabled, pending, required }: Props) {
    const [starting, setStarting] = useState(false);

    const start = () => {
        router.post(
            enable.url(),
            {},
            {
                preserveScroll: true,
                onStart: () => setStarting(true),
                onFinish: () => setStarting(false),
            },
        );
    };

    return (
        <PageBody width="form">
            <Head title="Akun saya" />
            <PageHeader title="Akun saya" />
            <AccountTabs current="security" />
            {enabled ? (
                <EnabledPanel required={required} />
            ) : pending ? (
                <PendingSetup />
            ) : (
                <div className="grid gap-4">
                    {required && (
                        <p role="status" className="rounded-lg border border-warning/40 bg-warning-tint p-3 text-sm">
                            Owner wajib memakai verifikasi dua langkah. Aktifkan dulu sebelum membuka halaman lain.
                        </p>
                    )}
                    <p className="text-sm text-muted-foreground">
                        Verifikasi dua langkah meminta kode dari aplikasi autentikator setiap kali masuk.
                    </p>
                    <div>
                        <Button
                            type="button"
                            data-action="ACC-2FA-ENABLE"
                            disabled={starting}
                            onClick={start}
                            className="w-full sm:w-auto"
                        >
                            {starting && <Spinner />}
                            {starting ? 'Memproses…' : 'Aktifkan verifikasi dua langkah'}
                        </Button>
                    </div>
                </div>
            )}
        </PageBody>
    );
}

TwoFactorPage.layout = { title: 'Akun saya' };
