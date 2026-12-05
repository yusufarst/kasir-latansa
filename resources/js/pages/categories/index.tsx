import { Head, router, useForm } from '@inertiajs/react';
import { CircleAlert, Plus } from 'lucide-react';
import { type FormEvent, useRef, useState } from 'react';

import { Field, focusFirstError } from '@/components/app/field';
import { ListEmpty } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { store, toggle, update } from '@/routes/categories';

type CategoryRow = { id: number; name: string; isActive: boolean; products: number; version: number };
type Props = { categories: CategoryRow[] };

const NAME_MAX = 60;

function ErrorAlert({ message }: { message?: string }) {
    if (!message) return null;
    return (
        <Alert variant="destructive" className="border-destructive/30 bg-destructive-tint text-destructive">
            <CircleAlert aria-hidden />
            <div className="col-start-2 text-sm">{message}</div>
        </Alert>
    );
}

/** CAT-ADD: one name field and the add button; the client_uuid is kept until success or a validation refusal. */
function AddCategory() {
    const form = useForm({ name: '', client_uuid: '' });
    const uuid = useRef('');
    const ref = useRef<HTMLFormElement>(null);
    const formError = (form.errors as Record<string, string | undefined>).form;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (form.data.name.trim() === '') return;
        if (!uuid.current) uuid.current = crypto.randomUUID();
        form.transform((d) => ({ name: d.name.trim(), client_uuid: uuid.current }));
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
        <form ref={ref} onSubmit={submit} noValidate data-action="CAT-ADD" className="mb-6 grid gap-3">
            <div className="grid gap-3 sm:grid-cols-[minmax(0,22rem)_auto] sm:items-start">
                <Field label="Nama kategori" error={form.errors.name}>
                    <Input
                        name="name"
                        data-action="CAT-ADD"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={NAME_MAX}
                        autoComplete="off"
                    />
                </Field>
                <Button
                    type="submit"
                    data-action="CAT-ADD"
                    disabled={form.processing || form.data.name.trim() === ''}
                    className="w-full sm:mt-[1.625rem] sm:w-auto"
                >
                    {form.processing ? <Spinner /> : <Plus aria-hidden />}
                    {form.processing ? 'Menyimpan…' : 'Tambah kategori'}
                </Button>
            </div>
            <ErrorAlert message={formError} />
        </form>
    );
}

/** CAT-RENAME: a dialog carrying the version the row was loaded with (STALE_VERSION on a concurrent edit). */
function RenameDialog({ category, onClose }: { category: CategoryRow; onClose: () => void }) {
    const form = useForm({ name: category.name, version: category.version });
    const ref = useRef<HTMLFormElement>(null);
    const formError = (form.errors as Record<string, string | undefined>).form ?? form.errors.version;
    const unchanged = form.data.name.trim() === category.name;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (unchanged || form.processing) return;
        form.transform((d) => ({ name: d.name.trim(), version: category.version }));
        form.put(update.url({ category: category.id }), {
            preserveScroll: true,
            onSuccess: onClose,
            onError: () => focusFirstError(ref.current),
        });
    };

    return (
        <ResponsiveDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title="Ubah kategori"
            busy={form.processing}
            footer={
                <>
                    <Button
                        type="button"
                        variant="outline"
                        data-action="CAT-RENAME"
                        disabled={form.processing}
                        onClick={onClose}
                    >
                        Batal
                    </Button>
                    <Button
                        type="submit"
                        form="category-rename"
                        data-action="CAT-RENAME"
                        disabled={form.processing || unchanged || form.data.name.trim() === ''}
                    >
                        {form.processing && <Spinner />}
                        {form.processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </>
            }
        >
            <form id="category-rename" ref={ref} onSubmit={submit} noValidate className="grid gap-4">
                <Field label="Nama kategori" error={form.errors.name}>
                    <Input
                        name="name"
                        data-action="CAT-RENAME"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={NAME_MAX}
                        autoComplete="off"
                        autoFocus
                    />
                </Field>
                <ErrorAlert message={formError} />
            </form>
        </ResponsiveDialog>
    );
}

/** SCR-CATEGORIES, Kategori: add, rename and deactivate; the server keeps names unique ignoring case. */
export default function CategoriesIndex({ categories }: Props) {
    const [renaming, setRenaming] = useState<CategoryRow | null>(null);
    const [busyId, setBusyId] = useState<number | null>(null);
    const [error, setError] = useState<string | undefined>();

    const flip = (c: CategoryRow) => {
        setError(undefined);
        router.post(
            toggle.url({ category: c.id }),
            {},
            {
                preserveScroll: true,
                onStart: () => setBusyId(c.id),
                onError: (errors) =>
                    setError((errors as Record<string, string | undefined>).form ?? 'Gagal menyimpan.'),
                onFinish: () => setBusyId(null),
            },
        );
    };

    return (
        <PageBody width="reading">
            <Head title="Kategori" />
            <PageHeader title="Kategori" context={`${categories.length} kategori`} />

            <AddCategory />
            <ErrorAlert message={error} />

            {categories.length === 0 ? (
                <ListEmpty message="Belum ada kategori. Tambahkan yang pertama di atas." />
            ) : (
                <ul className="divide-y rounded-[10px] border bg-background">
                    {categories.map((c, i) => (
                        <li
                            key={c.id}
                            className="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4"
                        >
                            <div className="flex min-w-0 items-start gap-3">
                                <span className="tabular w-7 shrink-0 pt-0.5 text-right text-sm text-muted-foreground">
                                    {i + 1}.
                                </span>
                                <div className="min-w-0">
                                    <p className="truncate font-medium">{c.name}</p>
                                    <p className="tabular mt-0.5 flex items-center gap-2 text-sm text-muted-foreground">
                                        {c.products} produk
                                        {c.isActive ? (
                                            <Badge className="border-transparent bg-success-tint text-success">
                                                Aktif
                                            </Badge>
                                        ) : (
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
                                    data-action="CAT-RENAME"
                                    disabled={busyId === c.id}
                                    onClick={() => setRenaming(c)}
                                    aria-label={`Ubah ${c.name}`}
                                    className="flex-1 sm:flex-none"
                                >
                                    Ubah
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    data-action="CAT-TOGGLE"
                                    disabled={busyId === c.id}
                                    onClick={() => flip(c)}
                                    aria-label={`${c.isActive ? 'Nonaktifkan' : 'Aktifkan'} ${c.name}`}
                                    className={cn(
                                        'flex-1 sm:flex-none',
                                        c.isActive && 'border-destructive text-destructive',
                                    )}
                                >
                                    {busyId === c.id && <Spinner />}
                                    {c.isActive ? 'Nonaktifkan' : 'Aktifkan'}
                                </Button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}

            {renaming && <RenameDialog key={renaming.id} category={renaming} onClose={() => setRenaming(null)} />}
        </PageBody>
    );
}

CategoriesIndex.layout = { title: 'Kategori' };
