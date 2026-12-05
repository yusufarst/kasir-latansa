import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, CircleAlert, Copy } from 'lucide-react';
import { type FormEvent, useRef, useState } from 'react';

import { Field, focusFirstError } from '@/components/app/field';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import InputError from '@/components/input-error';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useClipboard } from '@/hooks/use-clipboard';
import { cn } from '@/lib/utils';
import { index, resetPassword, store, toggle, update } from '@/routes/admin/users';

type RoleKey = 'owner' | 'admin' | 'cashier';
type Outlet = { id: number; code: string; name: string };
type RoleOption = { value: string; label: string };
type EditableUser = {
    id: number;
    name: string;
    username: string;
    role: RoleKey;
    outletIds: number[];
    isActive: boolean;
    hasPin: boolean;
    isSelf: boolean;
    version: number;
};
type Props = { user: EditableUser | null; outlets: Outlet[]; roles: RoleOption[] };

const ROLE_HELP: Record<string, string> = {
    owner: 'Semua akses, termasuk pengguna, pengaturan, dan laba.',
    admin: 'Operasional harian, stok, produk, persetujuan PIN.',
    cashier: 'Layar Kasir dan riwayat penjualan sendiri.',
};

function ErrorAlert({ message }: { message?: string }) {
    if (!message) return null;
    return (
        <Alert variant="destructive" className="border-destructive/30 bg-destructive-tint text-destructive">
            <CircleAlert aria-hidden />
            <div className="col-start-2 text-sm">{message}</div>
        </Alert>
    );
}

/** The temporary password is shown once; it stays in state until the page is left (USR-COPY). */
function TemporaryPassword({ username, password }: { username: string; password: string }) {
    const [copied, copy] = useClipboard();
    return (
        <section aria-labelledby="temp-pw-title" className="mb-6 grid gap-3 rounded-[10px] border bg-success-tint p-4">
            <h2 id="temp-pw-title" className="text-base font-semibold">
                Kata sandi sementara
            </h2>
            <p className="text-sm">
                Berikan kepada {username}. Kata sandi ini hanya tampil sekali dan wajib diganti saat masuk pertama.
            </p>
            <div className="rounded-md border bg-background px-3 py-3 font-mono text-xl tracking-wide break-all select-all">
                {password}
            </div>
            <div className="flex flex-wrap items-center gap-3">
                <Button type="button" variant="outline" data-action="USR-COPY" onClick={() => void copy(password)}>
                    <Copy aria-hidden />
                    Salin
                </Button>
                <span aria-live="polite" className="text-sm font-medium text-success">
                    {copied === password ? 'Disalin.' : ''}
                </span>
            </div>
        </section>
    );
}

function AccountActions({ user }: { user: EditableUser }) {
    const [dialog, setDialog] = useState<'reset' | 'deactivate' | null>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();

    const post = (url: string) => {
        setError(undefined);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onError: (errors) => setError((errors as Record<string, string | undefined>).form),
                onFinish: () => {
                    setBusy(false);
                    setDialog(null);
                },
            },
        );
    };

    return (
        <section aria-labelledby="acct-actions" className="mt-8 grid gap-3 border-t pt-6">
            <h2 id="acct-actions" className="text-base font-semibold">
                Tindakan akun
            </h2>
            <ErrorAlert message={error} />
            <div className="flex flex-col gap-2 sm:flex-row">
                <Button
                    type="button"
                    variant="outline"
                    data-action="USR-RESET"
                    disabled={busy}
                    onClick={() => setDialog('reset')}
                >
                    Reset kata sandi
                </Button>
                {user.isActive ? (
                    <Button
                        type="button"
                        variant="outline"
                        data-action="USR-TOGGLE"
                        disabled={busy}
                        onClick={() => setDialog('deactivate')}
                        className="border-destructive text-destructive"
                    >
                        Nonaktifkan pengguna
                    </Button>
                ) : (
                    <Button
                        type="button"
                        variant="outline"
                        data-action="USR-TOGGLE"
                        disabled={busy}
                        onClick={() => post(toggle.url({ user: user.id }))}
                    >
                        {busy && <Spinner />}
                        Aktifkan pengguna
                    </Button>
                )}
            </div>

            <ResponsiveDialog
                open={dialog === 'reset'}
                onOpenChange={(o) => !o && setDialog(null)}
                title="Reset kata sandi?"
                description={`Kata sandi lama tidak berlaku dan semua sesi ${user.name} berakhir.`}
                busy={busy}
                footer={
                    <>
                        <Button
                            type="button"
                            variant="outline"
                            data-action="USR-RESET"
                            disabled={busy}
                            onClick={() => setDialog(null)}
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            data-action="USR-RESET"
                            disabled={busy}
                            onClick={() => post(resetPassword.url({ user: user.id }))}
                        >
                            {busy && <Spinner />}
                            Reset kata sandi
                        </Button>
                    </>
                }
            >
                {null}
            </ResponsiveDialog>

            <ResponsiveDialog
                open={dialog === 'deactivate'}
                onOpenChange={(o) => !o && setDialog(null)}
                title={`Nonaktifkan ${user.name}?`}
                description={`${user.name} tidak bisa masuk lagi dan semua sesinya berakhir. Riwayatnya tetap tersimpan.`}
                busy={busy}
                footer={
                    <>
                        <Button
                            type="button"
                            variant="outline"
                            data-action="USR-TOGGLE"
                            disabled={busy}
                            onClick={() => setDialog(null)}
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            data-action="USR-TOGGLE"
                            disabled={busy}
                            onClick={() => post(toggle.url({ user: user.id }))}
                        >
                            {busy && <Spinner />}
                            Nonaktifkan pengguna
                        </Button>
                    </>
                }
            >
                {null}
            </ResponsiveDialog>
        </section>
    );
}

function UserFormBody({ user, outlets, roles }: Props) {
    const flashPassword = usePage().flash.temporaryPassword;
    // Keep the one-time password when later renders drop the flash; a newer one (reset) replaces it.
    const [temp, setTemp] = useState(flashPassword);
    const [seen, setSeen] = useState(flashPassword);
    if (flashPassword !== seen) {
        setSeen(flashPassword);
        if (flashPassword) setTemp(flashPassword);
    }

    const editing = user !== null;
    const form = useForm({
        name: user?.name ?? '',
        username: '',
        role: (user?.role ?? 'cashier') as string,
        outlet_ids: user?.outletIds ?? (outlets.length === 1 ? [outlets[0].id] : []),
        version: user?.version ?? 0,
        client_uuid: '',
    });
    const ref = useRef<HTMLFormElement>(null);
    const uuid = useRef('');
    const formError = (form.errors as Record<string, string | undefined>).form;
    const isOwner = form.data.role === 'owner';

    const toggleOutlet = (id: number, on: boolean) => {
        const next = on ? [...form.data.outlet_ids, id] : form.data.outlet_ids.filter((o) => o !== id);
        form.setData('outlet_ids', next);
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (editing) {
            form.transform((d) => ({
                name: d.name,
                role: d.role,
                outlet_ids: d.outlet_ids,
                version: user.version,
            }));
            form.put(update.url({ user: user.id }), {
                preserveScroll: true,
                onSuccess: () => form.setDefaults(),
                onError: () => focusFirstError(ref.current),
            });
            return;
        }
        // One client_uuid per attempt: kept across network retries, renewed after a validation rejection.
        if (!uuid.current) uuid.current = crypto.randomUUID();
        form.transform((d) => ({
            name: d.name,
            username: d.username,
            role: d.role,
            outlet_ids: d.outlet_ids,
            client_uuid: uuid.current,
        }));
        form.post(store.url(), {
            onSuccess: () => {
                uuid.current = '';
            },
            onError: () => {
                uuid.current = '';
                focusFirstError(ref.current);
            },
        });
    };

    const title = editing ? 'Ubah pengguna' : 'Tambah pengguna';

    return (
        <PageBody width="form">
            <Head title={title} />
            <Link
                href={index.url()}
                data-action="USR-BACK"
                className="mb-2 -ml-2 inline-flex h-11 items-center gap-1 rounded-md px-2 text-sm font-medium text-muted-foreground [@media(hover:hover)]:hover:text-foreground"
            >
                <ArrowLeft className="size-4" aria-hidden />
                Kembali
            </Link>
            <PageHeader
                title={title}
                context={
                    editing ? (
                        <span className="inline-flex items-center gap-2">
                            @{user.username}
                            {!user.isActive && (
                                <Badge className="border-transparent bg-muted text-muted-foreground">Nonaktif</Badge>
                            )}
                        </span>
                    ) : undefined
                }
            />

            {temp && <TemporaryPassword username={temp.username} password={temp.password} />}

            <form ref={ref} onSubmit={submit} noValidate className="grid gap-5" data-action="USR-SAVE">
                <Field label="Nama" error={form.errors.name}>
                    <Input
                        name="name"
                        data-action="USR-SAVE"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={80}
                        autoComplete="off"
                    />
                </Field>

                {editing ? (
                    <div className="grid gap-1.5">
                        <span className="text-sm font-medium">Username</span>
                        <p className="text-base md:text-sm">{user.username}</p>
                        <p className="text-caption text-muted-foreground">Username tidak bisa diubah.</p>
                    </div>
                ) : (
                    <Field
                        label="Username"
                        error={form.errors.username}
                        helper="3–30 karakter: huruf kecil, angka, titik, minus, garis bawah. Tidak bisa diubah."
                    >
                        <Input
                            name="username"
                            data-action="USR-SAVE"
                            value={form.data.username}
                            onChange={(e) => form.setData('username', e.target.value)}
                            maxLength={30}
                            autoCapitalize="none"
                            autoComplete="off"
                            spellCheck={false}
                        />
                    </Field>
                )}

                <fieldset className="grid gap-2" aria-describedby={user?.isSelf ? 'role-self-help' : undefined}>
                    <legend className="mb-1 text-sm font-medium">Peran</legend>
                    {roles.map((r) => {
                        const checked = form.data.role === r.value;
                        return (
                            <label
                                key={r.value}
                                data-compact-ok
                                className={cn(
                                    'flex min-h-14 cursor-pointer items-start gap-3 rounded-[10px] border bg-background p-3 transition-colors duration-[var(--dur-fast)]',
                                    checked && 'border-primary bg-secondary',
                                    user?.isSelf && 'cursor-not-allowed opacity-70',
                                )}
                            >
                                <input
                                    type="radio"
                                    name="role"
                                    value={r.value}
                                    data-action="USR-SAVE"
                                    checked={checked}
                                    disabled={user?.isSelf}
                                    onChange={() => form.setData('role', r.value)}
                                    className="mt-0.5 size-5 shrink-0 accent-primary"
                                />
                                <span className="min-w-0">
                                    <span className="block text-sm font-medium">{r.label}</span>
                                    <span className="text-caption block text-muted-foreground">
                                        {ROLE_HELP[r.value]}
                                    </span>
                                </span>
                            </label>
                        );
                    })}
                    {user?.isSelf && (
                        <p id="role-self-help" className="text-caption text-muted-foreground">
                            Peran akun sendiri tidak bisa diubah.
                        </p>
                    )}
                    <InputError message={form.errors.role} />
                </fieldset>

                {isOwner ? (
                    <p className="text-sm text-muted-foreground">Owner otomatis mengakses semua outlet.</p>
                ) : (
                    <fieldset className="grid gap-2">
                        <legend className="mb-1 text-sm font-medium">Outlet</legend>
                        {outlets.map((o) => (
                            <label
                                key={o.id}
                                data-compact-ok
                                className="flex min-h-11 cursor-pointer items-center gap-3 rounded-[10px] border bg-background px-3"
                            >
                                <Checkbox
                                    data-action="USR-SAVE"
                                    checked={form.data.outlet_ids.includes(o.id)}
                                    onCheckedChange={(v) => toggleOutlet(o.id, v === true)}
                                    className="size-5"
                                />
                                <span className="text-sm">
                                    {o.code} · {o.name}
                                </span>
                            </label>
                        ))}
                        <InputError message={form.errors.outlet_ids} />
                    </fieldset>
                )}

                <ErrorAlert message={formError ?? form.errors.version} />

                <div>
                    <Button
                        type="submit"
                        data-action="USR-SAVE"
                        disabled={form.processing || (editing && !form.isDirty)}
                        className="w-full sm:w-auto"
                    >
                        {form.processing && <Spinner />}
                        {form.processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </div>
            </form>

            {editing && !user.isSelf && <AccountActions user={user} />}
        </PageBody>
    );
}

/** SCR-USER-FORM, Tambah / Ubah pengguna (USR-SAVE, USR-RESET, USR-TOGGLE). Keyed so create and edit never share state. */
export default function UserForm(props: Props) {
    return <UserFormBody key={props.user?.id ?? 'new'} {...props} />;
}

UserForm.layout = { title: 'Pengguna' };
