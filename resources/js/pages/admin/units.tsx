import { Head, useForm } from '@inertiajs/react';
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
import { store, update } from '@/routes/admin/units';

type UnitRow = { id: number; code: string; name: string; allowsDecimal: boolean; products: number; version: number };

const CODE_MAX = 10;
const NAME_MAX = 30;
const DECIMAL_HELP = 'Boleh pecahan, misalnya 1,5 meter. Tidak bisa diubah setelah ada produk yang memakai satuan ini.';

/** UNIT-ADD: code, name and the decimals flag; the client_uuid is kept until success or a validation refusal. */
function AddUnit() {
    const form = useForm({ code: '', name: '', allows_decimal: false, client_uuid: '' });
    const uuid = useRef('');
    const ref = useRef<HTMLFormElement>(null);
    const formError = (form.errors as Record<string, string | undefined>).form;
    const ready = form.data.code.trim() !== '' && form.data.name.trim() !== '';

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (form.processing || !ready) return;
        if (!uuid.current) uuid.current = crypto.randomUUID();
        form.transform((d) => ({ ...d, code: d.code.trim(), name: d.name.trim(), client_uuid: uuid.current }));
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
        <form ref={ref} onSubmit={submit} noValidate data-action="UNIT-ADD" className="mb-6 grid gap-3">
            <div className="grid gap-3 sm:grid-cols-[minmax(0,9rem)_minmax(0,16rem)_auto] sm:items-start">
                <Field label="Kode" error={form.errors.code}>
                    <Input
                        name="code"
                        value={form.data.code}
                        onChange={(e) => form.setData('code', e.target.value)}
                        maxLength={CODE_MAX}
                        autoComplete="off"
                    />
                </Field>
                <Field label="Nama satuan" error={form.errors.name}>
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
                    disabled={form.processing || !ready}
                    className="w-full sm:mt-[1.625rem] sm:w-auto"
                >
                    {form.processing ? <Spinner /> : <Plus aria-hidden />}
                    {form.processing ? 'Menyimpan…' : 'Tambah satuan'}
                </Button>
            </div>
            <div>
                <label data-compact-ok className="flex min-h-11 items-center gap-2 text-sm md:min-h-9">
                    <Checkbox
                        checked={form.data.allows_decimal}
                        onCheckedChange={(v) => form.setData('allows_decimal', v === true)}
                        className="size-5"
                    />
                    Boleh desimal
                </label>
                <p className="text-caption text-muted-foreground">{DECIMAL_HELP}</p>
            </div>
            <FormAlert message={formError} />
        </form>
    );
}

/** UNIT-EDIT: the decimals flag is locked while any product uses the unit; the version guards concurrent edits. */
function EditDialog({ unit, onClose }: { unit: UnitRow; onClose: () => void }) {
    const form = useForm({
        code: unit.code,
        name: unit.name,
        allows_decimal: unit.allowsDecimal,
        version: unit.version,
    });
    const ref = useRef<HTMLFormElement>(null);
    const errors = form.errors as Record<string, string | undefined>;
    const locked = unit.products > 0;
    const unchanged =
        form.data.code.trim() === unit.code &&
        form.data.name.trim() === unit.name &&
        form.data.allows_decimal === unit.allowsDecimal;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (unchanged || form.processing) return;
        form.transform((d) => ({ ...d, code: d.code.trim(), name: d.name.trim(), version: unit.version }));
        form.put(update.url({ unit: unit.id }), {
            preserveScroll: true,
            onSuccess: onClose,
            onError: () => focusFirstError(ref.current),
        });
    };

    return (
        <ResponsiveDialog
            open
            onOpenChange={(o) => !o && onClose()}
            title="Ubah satuan"
            busy={form.processing}
            footer={
                <>
                    <Button
                        type="button"
                        variant="outline"
                        data-action="UNIT-EDIT"
                        disabled={form.processing}
                        onClick={onClose}
                    >
                        Batal
                    </Button>
                    <Button
                        type="submit"
                        form="unit-edit"
                        data-action="UNIT-EDIT"
                        disabled={
                            form.processing || unchanged || form.data.code.trim() === '' || form.data.name.trim() === ''
                        }
                    >
                        {form.processing && <Spinner />}
                        {form.processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </>
            }
        >
            <form id="unit-edit" ref={ref} onSubmit={submit} noValidate className="grid gap-4">
                <Field label="Kode" error={form.errors.code}>
                    <Input
                        name="code"
                        data-action="UNIT-EDIT"
                        value={form.data.code}
                        onChange={(e) => form.setData('code', e.target.value)}
                        maxLength={CODE_MAX}
                        autoComplete="off"
                        autoFocus
                    />
                </Field>
                <Field label="Nama satuan" error={form.errors.name}>
                    <Input
                        name="name"
                        data-action="UNIT-EDIT"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={NAME_MAX}
                        autoComplete="off"
                    />
                </Field>
                <div>
                    <label data-compact-ok className="flex min-h-11 items-center gap-2 text-sm md:min-h-9">
                        <Checkbox
                            data-action="UNIT-EDIT"
                            checked={form.data.allows_decimal}
                            disabled={locked}
                            onCheckedChange={(v) => form.setData('allows_decimal', v === true)}
                            className="size-5"
                        />
                        Boleh desimal
                    </label>
                    <p className="text-caption text-muted-foreground">
                        {locked ? `Dikunci: ${unit.products} produk memakai satuan ini.` : DECIMAL_HELP}
                    </p>
                    {errors.allows_decimal && <p className="mt-1 text-sm text-destructive">{errors.allows_decimal}</p>}
                </div>
                <FormAlert message={errors.form ?? form.errors.version} />
            </form>
        </ResponsiveDialog>
    );
}

/** SCR-ADMIN-UNITS, Satuan: add and rename units; decimals can change only while no product uses the unit. */
export default function Units({ units }: { units: UnitRow[] }) {
    const [editing, setEditing] = useState<UnitRow | null>(null);

    return (
        <PageBody width="reading">
            <Head title="Satuan" />
            <PageHeader title="Satuan" context={`${units.length} satuan`} />

            <AddUnit />

            <ul className="divide-y rounded-[10px] border bg-background">
                {units.map((u, i) => (
                    <li
                        key={u.id}
                        className="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4"
                    >
                        <div className="flex min-w-0 items-start gap-3">
                            <span className="tabular w-7 shrink-0 pt-0.5 text-right text-sm text-muted-foreground">
                                {i + 1}.
                            </span>
                            <div className="min-w-0">
                                <p className="truncate font-medium">
                                    {u.name} <span className="font-normal text-muted-foreground">({u.code})</span>
                                </p>
                                <p className="tabular mt-0.5 flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                                    {u.products} produk
                                    {u.allowsDecimal && (
                                        <Badge className="border-transparent bg-secondary text-secondary-foreground">
                                            Desimal
                                        </Badge>
                                    )}
                                </p>
                            </div>
                        </div>
                        <div className="flex pl-10 sm:pl-0">
                            <Button
                                type="button"
                                variant="outline"
                                data-action="UNIT-EDIT"
                                onClick={() => setEditing(u)}
                                aria-label={`Ubah ${u.name}`}
                                className="flex-1 sm:flex-none"
                            >
                                Ubah
                            </Button>
                        </div>
                    </li>
                ))}
            </ul>

            {editing && <EditDialog key={editing.id} unit={editing} onClose={() => setEditing(null)} />}
        </PageBody>
    );
}

Units.layout = { title: 'Satuan' };
