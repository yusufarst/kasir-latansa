import { Head, router, useForm } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { type FormEvent, useRef, useState } from 'react';

import { Field, focusFirstError } from '@/components/app/field';
import { FormAlert } from '@/components/app/form-alert';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { store, toggle, update } from '@/routes/admin/payment-methods';

type Method = {
    id: number;
    name: string;
    isCash: boolean;
    requiresReference: boolean;
    sortOrder: number;
    isActive: boolean;
    version: number;
};

const NAME_MAX = 40;

/** PM-ADD: name and the reference flag; the client_uuid is kept until success or a validation refusal. */
function AddMethod() {
    const form = useForm({ name: '', requires_reference: false, client_uuid: '' });
    const uuid = useRef('');
    const ref = useRef<HTMLFormElement>(null);
    const formError = (form.errors as Record<string, string | undefined>).form;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (form.processing || form.data.name.trim() === '') return;
        if (!uuid.current) uuid.current = crypto.randomUUID();
        form.transform((d) => ({ ...d, name: d.name.trim(), client_uuid: uuid.current }));
        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                uuid.current = '';
                form.reset();
            },
            onError: () => {
                uuid.current = '';
                focusFirstError(ref.current);
            },
        });
    };

    return (
        <form ref={ref} onSubmit={submit} noValidate data-action="PM-ADD" className="mb-6 grid gap-3">
            <div className="grid gap-3 sm:grid-cols-[minmax(0,22rem)_auto] sm:items-start">
                <Field label="Nama metode" error={form.errors.name}>
                    <Input
                        name="name"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={NAME_MAX}
                        autoComplete="off"
                    />
                </Field>
                <Button
                    type="submit"
                    disabled={form.processing || form.data.name.trim() === ''}
                    className="w-full sm:mt-[1.625rem] sm:w-auto"
                >
                    {form.processing ? <Spinner /> : <Plus aria-hidden />}
                    {form.processing ? 'Menyimpan…' : 'Tambah metode'}
                </Button>
            </div>
            <label data-compact-ok className="flex min-h-11 items-center gap-2 text-sm md:min-h-9">
                <Checkbox
                    checked={form.data.requires_reference}
                    onCheckedChange={(v) => form.setData('requires_reference', v === true)}
                    className="size-5"
                />
                Minta no. referensi
            </label>
            <FormAlert message={formError} />
        </form>
    );
}

/** PM-EDIT: a dialog carrying the version the row was loaded with (STALE_VERSION on a concurrent edit). */
function EditDialog({ method, onClose }: { method: Method; onClose: () => void }) {
    const form = useForm({
        name: method.name,
        sort_order: String(method.sortOrder),
        requires_reference: method.requiresReference,
        version: method.version,
    });
    const ref = useRef<HTMLFormElement>(null);
    const errors = form.errors as Record<string, string | undefined>;
    const unchanged =
        form.data.name.trim() === method.name &&
        form.data.sort_order.trim() === String(method.sortOrder) &&
        form.data.requires_reference === method.requiresReference;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (unchanged || form.processing) return;
        form.transform((d) => ({
            ...d,
            name: d.name.trim(),
            sort_order: d.sort_order.trim(),
            version: method.version,
        }));
        form.put(update.url({ method: method.id }), {
            preserveScroll: true,
            onSuccess: onClose,
            onError: () => focusFirstError(ref.current),
        });
    };

    return (
        <ResponsiveDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title="Ubah metode pembayaran"
            busy={form.processing}
            footer={
                <>
                    <Button
                        type="button"
                        variant="outline"
                        data-action="PM-EDIT"
                        disabled={form.processing}
                        onClick={onClose}
                    >
                        Batal
                    </Button>
                    <Button
                        type="submit"
                        form="method-edit"
                        data-action="PM-EDIT"
                        disabled={form.processing || unchanged || form.data.name.trim() === ''}
                    >
                        {form.processing && <Spinner />}
                        {form.processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </>
            }
        >
            <form id="method-edit" ref={ref} onSubmit={submit} noValidate className="grid gap-4">
                <Field label="Nama metode" error={form.errors.name}>
                    <Input
                        name="name"
                        data-action="PM-EDIT"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={NAME_MAX}
                        autoComplete="off"
                        autoFocus
                    />
                </Field>
                <Field
                    label="Urutan"
                    error={form.errors.sort_order}
                    helper="Angka kecil tampil lebih dulu di layar bayar."
                >
                    <Input
                        name="sort_order"
                        data-action="PM-EDIT"
                        inputMode="numeric"
                        value={form.data.sort_order}
                        onChange={(e) => form.setData('sort_order', e.target.value.replace(/\D/g, '').slice(0, 3))}
                        autoComplete="off"
                    />
                </Field>
                {method.isCash ? (
                    <p className="text-sm text-muted-foreground">
                        Metode tunai tidak memakai nomor referensi dan tidak bisa dinonaktifkan.
                    </p>
                ) : (
                    <label data-compact-ok className="flex min-h-11 items-center gap-2 text-sm md:min-h-9">
                        <Checkbox
                            data-action="PM-EDIT"
                            checked={form.data.requires_reference}
                            onCheckedChange={(v) => form.setData('requires_reference', v === true)}
                            className="size-5"
                        />
                        Minta no. referensi
                    </label>
                )}
                {errors.requires_reference && <p className="text-sm text-destructive">{errors.requires_reference}</p>}
                <FormAlert message={errors.form ?? form.errors.version} />
            </form>
        </ResponsiveDialog>
    );
}

/** SCR-ADMIN-PAY, Metode pembayaran: the cash method is fixed; the others can be added, edited and deactivated. */
export default function PaymentMethods({ methods }: { methods: Method[] }) {
    const [editing, setEditing] = useState<Method | null>(null);
    const [busyId, setBusyId] = useState<number | null>(null);
    const [error, setError] = useState<string | undefined>();

    const flip = (m: Method) => {
        setError(undefined);
        router.post(
            toggle.url({ method: m.id }),
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyId(m.id),
                onError: (errors) =>
                    setError((errors as Record<string, string | undefined>).form ?? 'Gagal menyimpan.'),
                onFinish: () => setBusyId(null),
            },
        );
    };

    return (
        <PageBody width="reading">
            <Head title="Metode pembayaran" />
            <PageHeader title="Metode pembayaran" context={`${methods.length} metode`} />

            <AddMethod />
            <FormAlert message={error} />

            <ul className="divide-y rounded-[10px] border bg-background">
                {methods.map((m, i) => (
                    <li
                        key={m.id}
                        className="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4"
                    >
                        <div className="flex min-w-0 items-start gap-3">
                            <span className="tabular w-7 shrink-0 pt-0.5 text-right text-sm text-muted-foreground">
                                {i + 1}.
                            </span>
                            <div className="min-w-0">
                                <p className="truncate font-medium">{m.name}</p>
                                <p className="mt-0.5 flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                                    <span className="tabular">Urutan {m.sortOrder}</span>
                                    {m.isCash && (
                                        <Badge className="border-transparent bg-secondary text-secondary-foreground">
                                            Tunai · selalu aktif
                                        </Badge>
                                    )}
                                    {m.requiresReference && (
                                        <Badge className="border-transparent bg-secondary text-secondary-foreground">
                                            Minta no. referensi
                                        </Badge>
                                    )}
                                    {!m.isActive && (
                                        <Badge className="border-transparent bg-muted text-muted-foreground">
                                            Nonaktif
                                        </Badge>
                                    )}
                                </p>
                            </div>
                        </div>
                        <div className="flex gap-2 pl-10 sm:pl-0">
                            <Button
                                type="button"
                                variant="outline"
                                data-action="PM-EDIT"
                                disabled={busyId === m.id}
                                onClick={() => setEditing(m)}
                                aria-label={`Ubah ${m.name}`}
                                className="flex-1 sm:flex-none"
                            >
                                Ubah
                            </Button>
                            {!m.isCash && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    data-action="PM-TOGGLE"
                                    disabled={busyId === m.id}
                                    onClick={() => flip(m)}
                                    aria-label={`${m.isActive ? 'Nonaktifkan' : 'Aktifkan'} ${m.name}`}
                                    className={cn(
                                        'flex-1 sm:flex-none',
                                        m.isActive && 'border-destructive text-destructive',
                                    )}
                                >
                                    {busyId === m.id && <Spinner />}
                                    {m.isActive ? 'Nonaktifkan' : 'Aktifkan'}
                                </Button>
                            )}
                        </div>
                    </li>
                ))}
            </ul>

            {editing && <EditDialog key={editing.id} method={editing} onClose={() => setEditing(null)} />}
        </PageBody>
    );
}

PaymentMethods.layout = { title: 'Metode pembayaran' };
