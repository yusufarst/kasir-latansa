import { useForm } from '@inertiajs/react';
import { CircleAlert, Plus } from 'lucide-react';
import { type FormEvent, useRef, useState } from 'react';

import { Field, focusFirstError } from '@/components/app/field';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { store } from '@/routes/categories';

const NAME_MAX = 60;

/**
 * PF-CATEGORY-NEW (KASIR-GAP-011): adds a category from the product form through `categories.store` with a
 * client_uuid kept until success or a validation refusal, then selects it. The product form keeps every value
 * typed so far: the page reloads with preserved state and this dialog never submits the product form.
 */
export function CategoryNewDialog({ onCreated }: { onCreated: (id: number) => void }) {
    const online = useOnline();
    const [open, setOpen] = useState(false);
    const form = useForm({ name: '' });
    const uuid = useRef('');
    const ref = useRef<HTMLFormElement>(null);
    const formError = (form.errors as Record<string, string | undefined>).form;
    const empty = form.data.name.trim() === '';

    const close = () => {
        setOpen(false);
        form.reset();
        form.clearErrors();
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        e.stopPropagation(); // the dialog is portalled out of the product form, but React events still bubble to it
        if (empty || form.processing) return;
        if (!uuid.current) uuid.current = crypto.randomUUID();
        form.transform((d) => ({ name: d.name.trim(), client_uuid: uuid.current }));
        form.post(store.url(), {
            preserveScroll: true,
            preserveState: true,
            errorBag: 'newCategory',
            onSuccess: (page) => {
                uuid.current = '';
                const created = page.flash.createdCategory;
                if (created) onCreated(created.id);
                close();
            },
            onError: () => {
                uuid.current = '';
                focusFirstError(ref.current);
            },
        });
    };

    return (
        <>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                data-action="PF-CATEGORY-NEW"
                onClick={() => setOpen(true)}
                className="-ml-2 h-11 w-fit text-primary md:h-8"
            >
                <Plus aria-hidden />
                Kategori baru
            </Button>
            <ResponsiveDialog
                open={open}
                onOpenChange={(o) => (o ? setOpen(true) : close())}
                title="Kategori baru"
                description="Kategori ini langsung dipilih untuk produk. Isian lain di form tetap tersimpan."
                busy={form.processing}
                footer={
                    <>
                        <Button
                            type="button"
                            variant="outline"
                            data-action="PF-CATEGORY-NEW"
                            disabled={form.processing}
                            onClick={close}
                        >
                            Batal
                        </Button>
                        <Button
                            type="submit"
                            form="category-new"
                            data-action="PF-CATEGORY-NEW"
                            disabled={form.processing || empty || !online}
                        >
                            {form.processing && <Spinner />}
                            {form.processing ? 'Menyimpan…' : online ? 'Tambah kategori' : 'Menunggu koneksi'}
                        </Button>
                    </>
                }
            >
                <form id="category-new" ref={ref} onSubmit={submit} noValidate className="grid gap-4">
                    <Field label="Nama kategori" error={form.errors.name}>
                        <Input
                            name="name"
                            data-action="PF-CATEGORY-NEW"
                            value={form.data.name}
                            onChange={(e) => form.setData('name', e.target.value)}
                            maxLength={NAME_MAX}
                            autoComplete="off"
                            autoFocus
                        />
                    </Field>
                    {formError && (
                        <Alert
                            variant="destructive"
                            className="border-destructive/30 bg-destructive-tint text-destructive"
                        >
                            <CircleAlert aria-hidden />
                            <div className="col-start-2 text-sm">{formError}</div>
                        </Alert>
                    )}
                </form>
            </ResponsiveDialog>
        </>
    );
}
