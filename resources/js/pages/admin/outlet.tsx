import { Head, useForm } from '@inertiajs/react';
import { Printer } from 'lucide-react';
import { type FormEvent, useRef, useState } from 'react';

import { Field, focusFirstError } from '@/components/app/field';
import { FormAlert } from '@/components/app/form-alert';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { loadDevice } from '@/lib/device';
import { printUrl } from '@/lib/print';
import { cn } from '@/lib/utils';
import { update } from '@/routes/admin/outlet';
import { testReceipt } from '@/routes/device';

type Outlet = {
    code: string;
    name: string;
    address: string;
    phone: string;
    receiptHeader: string;
    receiptFooter: string;
    allowNegativeStock: boolean;
    version: number;
};

const RECEIPT_MAX = 200;

const POLICIES = [
    { value: false, label: 'Blokir', help: 'Penjualan, pengeluaran, dan hitung stok yang membuat stok minus ditolak.' },
    { value: true, label: 'Izinkan', help: 'Stok boleh minus. Cocok bila barang dijual sebelum sempat dicatat masuk.' },
] as const;

function OutletForm({ outlet }: { outlet: Outlet }) {
    const form = useForm({
        name: outlet.name,
        address: outlet.address,
        phone: outlet.phone,
        receipt_header: outlet.receiptHeader,
        receipt_footer: outlet.receiptFooter,
        allow_negative_stock: outlet.allowNegativeStock,
    });
    // The version this form was loaded with (COMMON-STANDARD §3.4). A refused save reloads the props with
    // someone else's newer version, but the form keeps its input and its old version, so a retry is refused
    // again until the page is reloaded; only a successful save moves it forward.
    const loaded = useRef(outlet.version);
    const ref = useRef<HTMLFormElement>(null);
    const [printing, setPrinting] = useState(false);
    const [printFailed, setPrintFailed] = useState(false);
    const errors = form.errors as Record<string, string | undefined>;
    const width = loadDevice().paperWidth;
    const receiptUrl = testReceipt.url({ query: { width } });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (form.processing || !form.isDirty) return;
        form.transform((d) => ({ ...d, name: d.name.trim(), version: loaded.current }));
        form.put(update.url(), {
            preserveScroll: true,
            onSuccess: (page) => {
                loaded.current = (page.props as unknown as { outlet: Outlet }).outlet.version;
                form.setDefaults();
            },
            onError: () => focusFirstError(ref.current),
        });
    };

    const printTest = async () => {
        setPrinting(true);
        setPrintFailed((await printUrl(receiptUrl)) === 'failed');
        setPrinting(false);
    };

    return (
        <PageBody width="form">
            <Head title="Outlet & struk" />
            <PageHeader title="Outlet & struk" context={`${outlet.code} · ${outlet.name}`} />

            <form ref={ref} onSubmit={submit} noValidate data-action="OUT-SAVE" className="grid gap-5">
                <div className="grid gap-1.5">
                    <span className="text-sm font-medium">Kode outlet</span>
                    <p className="tabular text-base font-semibold" data-testid="outlet-code">
                        {outlet.code}
                    </p>
                    <p className="text-caption text-muted-foreground">
                        Kode ini ada di setiap nomor dokumen dan tidak bisa diubah.
                    </p>
                </div>

                <Field label="Nama outlet" error={form.errors.name}>
                    <Input
                        name="name"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={80}
                        autoComplete="off"
                    />
                </Field>
                <Field label="Alamat (opsional)" error={form.errors.address}>
                    <Input
                        name="address"
                        value={form.data.address}
                        onChange={(e) => form.setData('address', e.target.value)}
                        maxLength={200}
                        autoComplete="off"
                    />
                </Field>
                <Field label="Telepon (opsional)" error={form.errors.phone}>
                    <Input
                        name="phone"
                        type="tel"
                        inputMode="tel"
                        value={form.data.phone}
                        onChange={(e) => form.setData('phone', e.target.value)}
                        maxLength={30}
                        autoComplete="off"
                    />
                </Field>

                <Field
                    label="Teks di atas struk (opsional)"
                    error={form.errors.receipt_header}
                    helper={`${form.data.receipt_header.length}/${RECEIPT_MAX} karakter`}
                >
                    <Textarea
                        name="receipt_header"
                        value={form.data.receipt_header}
                        onChange={(e) => form.setData('receipt_header', e.target.value)}
                        maxLength={RECEIPT_MAX}
                        rows={2}
                    />
                </Field>
                <Field
                    label="Teks di bawah struk (opsional)"
                    error={form.errors.receipt_footer}
                    helper={`${form.data.receipt_footer.length}/${RECEIPT_MAX} karakter. Kosong berarti "Terima kasih atas kunjungan Anda".`}
                >
                    <Textarea
                        name="receipt_footer"
                        value={form.data.receipt_footer}
                        onChange={(e) => form.setData('receipt_footer', e.target.value)}
                        maxLength={RECEIPT_MAX}
                        rows={2}
                    />
                </Field>

                <fieldset className="grid gap-2">
                    <legend className="mb-1 text-sm font-medium">Stok minus</legend>
                    {POLICIES.map((p) => {
                        const checked = form.data.allow_negative_stock === p.value;
                        return (
                            <label
                                key={p.label}
                                data-compact-ok
                                className={cn(
                                    'flex min-h-14 cursor-pointer items-start gap-3 rounded-[10px] border bg-background p-3 transition-colors duration-[var(--dur-fast)]',
                                    checked && 'border-primary bg-secondary',
                                )}
                            >
                                <input
                                    type="radio"
                                    name="allow_negative_stock"
                                    checked={checked}
                                    onChange={() => form.setData('allow_negative_stock', p.value)}
                                    className="mt-0.5 size-5 shrink-0 accent-primary"
                                />
                                <span className="min-w-0">
                                    <span className="block text-sm font-medium">{p.label}</span>
                                    <span className="text-caption block text-muted-foreground">{p.help}</span>
                                </span>
                            </label>
                        );
                    })}
                    {errors.allow_negative_stock && (
                        <p className="text-sm text-destructive">{errors.allow_negative_stock}</p>
                    )}
                </fieldset>

                <FormAlert message={errors.form ?? errors.version} />

                <div className="flex flex-col gap-2 sm:flex-row">
                    <Button
                        type="submit"
                        data-action="OUT-SAVE"
                        disabled={form.processing || !form.isDirty}
                        className="w-full sm:w-auto"
                    >
                        {form.processing && <Spinner />}
                        {form.processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                </div>
            </form>

            <section className="mt-8 grid gap-2 border-t pt-6" aria-labelledby="test-receipt">
                <h2 id="test-receipt" className="text-title-section">
                    Struk uji
                </h2>
                <p className="text-sm text-muted-foreground">
                    Mencetak teks yang sudah disimpan, selebar {width} mm (atur di Perangkat ini).
                    {form.isDirty && ' Simpan dulu bila teks di atas baru diubah.'}
                </p>
                <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <Button
                        type="button"
                        variant="outline"
                        data-action="OUT-TEST-RECEIPT"
                        disabled={printing}
                        onClick={() => void printTest()}
                        className="w-full sm:w-auto"
                    >
                        {printing ? <Spinner /> : <Printer aria-hidden />}
                        Cetak struk uji
                    </Button>
                    {printFailed && (
                        <p className="text-sm text-destructive">
                            Struk belum tercetak.{' '}
                            <a
                                href={receiptUrl}
                                target="_blank"
                                rel="noreferrer"
                                data-action="OUT-TEST-RECEIPT"
                                className="inline-flex min-h-11 items-center font-medium underline underline-offset-4 md:min-h-0"
                            >
                                Buka struk
                            </a>
                        </p>
                    )}
                </div>
            </section>
        </PageBody>
    );
}

/** SCR-ADMIN-OUTLET, Outlet & struk: edits the active outlet; the code is shown, never edited. */
export default function AdminOutlet({ outlet }: { outlet: Outlet }) {
    return <OutletForm outlet={outlet} />;
}

AdminOutlet.layout = { title: 'Outlet & struk' };
