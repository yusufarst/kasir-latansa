import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Camera, CircleAlert, ImagePlus, Plus, X } from 'lucide-react';
import { type ChangeEvent, type FormEvent, type KeyboardEvent, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { Field, focusFirstError } from '@/components/app/field';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
import InputError from '@/components/input-error';
import { CategoryNewDialog } from '@/components/products/category-new-dialog';
import { LabelDialog } from '@/components/products/label-dialog';
import { PackField } from '@/components/products/pack-field';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useIsPhone } from '@/hooks/use-media-query';
import { formatMoney } from '@/lib/format';
import { getJson } from '@/lib/http';
import { packPayload, type PackRow, packRows, type SavedPack } from '@/lib/packs';
import { parseMoney } from '@/lib/money';
import { PHOTO_ACCEPT, PHOTO_FORMAT_ERROR, PhotoError, shrinkPhoto } from '@/lib/photo';
import { useCan } from '@/lib/permissions';
import { parseQty, qtyToInput } from '@/lib/qty';
import { cn } from '@/lib/utils';
import { lookup } from '@/routes/catalog';
import { edit, index, store, toggle, update } from '@/routes/products';
import { show as stockItem } from '@/routes/stock/items';

type Unit = { id: number; code: string; name: string; allowsDecimal: boolean };
type Category = { id: number; name: string };
type EditableProduct = {
    id: number;
    code: string;
    name: string;
    categoryId: number | null;
    unitId: number;
    unitLocked: boolean;
    price: number;
    minStockMilli: number;
    trackStock: boolean;
    isSellable: boolean;
    isActive: boolean;
    photo: { thumb: string; card: string; full: string } | null;
    barcodes: { id: number; code: string }[];
    packs: SavedPack[];
    version: number;
};
type Props = {
    product: EditableProduct | null;
    defaults: { unitId: number | null; categoryId: number | null } | null;
    units: Unit[];
    categories: Category[];
};

type ProductData = {
    name: string;
    code: string;
    category_id: string;
    unit_id: string;
    price: string;
    min_stock: string;
    track_stock: boolean;
    is_sellable: boolean;
    barcodes: string[];
    packs: PackRow[];
};

const MAX_BARCODES = 20;
const BARCODE_MAX = 64;

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-base text-foreground outline-none transition-[border-color] duration-[var(--dur-fast)] focus-visible:border-ring aria-invalid:border-destructive pointer-coarse:h-11 md:text-sm';

function ErrorAlert({ message }: { message?: string }) {
    if (!message) return null;
    return (
        <Alert variant="destructive" className="border-destructive/30 bg-destructive-tint text-destructive">
            <CircleAlert aria-hidden />
            <div className="col-start-2 text-sm">{message}</div>
        </Alert>
    );
}

/** Photo state of PF-PHOTO-*: a new photo (shrunk in the browser) and a pending removal; applied only by Simpan. */
function usePhoto() {
    const [picked, setPicked] = useState<{ file: File; url: string } | null>(null);
    const [removed, setRemoved] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const urlRef = useRef<string | null>(null);

    useEffect(
        () => () => {
            if (urlRef.current) URL.revokeObjectURL(urlRef.current);
        },
        [],
    );

    const drop = () => {
        if (urlRef.current) URL.revokeObjectURL(urlRef.current);
        urlRef.current = null;
    };

    const pick = async (file: File) => {
        setError(null);
        setBusy(true);
        try {
            const out = await shrinkPhoto(file);
            drop();
            const url = URL.createObjectURL(out);
            urlRef.current = url;
            setPicked({ file: out, url });
            setRemoved(false);
        } catch (e) {
            setError(e instanceof PhotoError ? e.message : PHOTO_FORMAT_ERROR);
        } finally {
            setBusy(false);
        }
    };

    return {
        picked,
        removed,
        busy,
        error,
        pick,
        cancelNew: () => {
            drop();
            setPicked(null);
            setError(null);
        },
        remove: () => setRemoved(true),
        undoRemove: () => setRemoved(false),
        reset: () => {
            drop();
            setPicked(null);
            setRemoved(false);
            setError(null);
        },
    };
}

type PhotoApi = ReturnType<typeof usePhoto>;

/** PF-PHOTO-PICK / CAMERA / REMOVE: 96 px preview, controls and the status line of COMMON-STANDARD §3.7. */
function PhotoField({ saved, photo, serverError }: { saved: string | null; photo: PhotoApi; serverError?: string }) {
    const isPhone = useIsPhone();
    const pickRef = useRef<HTMLInputElement>(null);
    const cameraRef = useRef<HTMLInputElement>(null);

    const shown = photo.picked ? photo.picked.url : photo.removed ? null : saved;
    const hasPhoto = shown !== null;

    const onFile = (e: ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        e.target.value = '';
        if (file) void photo.pick(file);
    };

    return (
        <fieldset className="grid gap-2">
            <legend className="mb-1 text-sm font-medium">Foto</legend>
            <div className="flex items-start gap-4">
                <div className="relative shrink-0">
                    <ProductThumb key={shown ?? 'none'} src={shown} size={96} />
                    {photo.picked && (
                        <Badge className="absolute top-1 left-1 border-transparent bg-primary text-primary-foreground">
                            Baru
                        </Badge>
                    )}
                </div>
                <div className="flex min-w-0 flex-1 flex-col items-start gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        data-action="PF-PHOTO-PICK"
                        disabled={photo.busy}
                        onClick={() => pickRef.current?.click()}
                    >
                        {photo.busy ? <Spinner /> : <ImagePlus aria-hidden />}
                        {photo.busy ? 'Memproses…' : hasPhoto ? 'Ganti foto' : 'Pilih foto'}
                    </Button>
                    {isPhone && (
                        <Button
                            type="button"
                            variant="outline"
                            data-action="PF-PHOTO-CAMERA"
                            disabled={photo.busy}
                            onClick={() => cameraRef.current?.click()}
                        >
                            <Camera aria-hidden />
                            Ambil foto
                        </Button>
                    )}
                    {photo.picked ? (
                        <Button
                            type="button"
                            variant="ghost"
                            data-action="PF-PHOTO-REMOVE"
                            disabled={photo.busy}
                            onClick={photo.cancelNew}
                        >
                            Batalkan foto baru
                        </Button>
                    ) : photo.removed ? (
                        <Button
                            type="button"
                            variant="ghost"
                            data-action="PF-PHOTO-REMOVE"
                            disabled={photo.busy}
                            onClick={photo.undoRemove}
                        >
                            Urungkan hapus
                        </Button>
                    ) : (
                        saved && (
                            <Button
                                type="button"
                                variant="ghost"
                                data-action="PF-PHOTO-REMOVE"
                                disabled={photo.busy}
                                onClick={photo.remove}
                                className="text-destructive"
                            >
                                Hapus foto
                            </Button>
                        )
                    )}
                </div>
            </div>
            <input
                ref={pickRef}
                type="file"
                accept={PHOTO_ACCEPT}
                className="hidden"
                tabIndex={-1}
                aria-hidden
                onChange={onFile}
            />
            <input
                ref={cameraRef}
                type="file"
                accept={PHOTO_ACCEPT}
                capture="environment"
                className="hidden"
                tabIndex={-1}
                aria-hidden
                onChange={onFile}
            />
            <p aria-live="polite" className="text-sm">
                {photo.picked
                    ? `Foto baru siap: ${photo.picked.file.name}. Tersimpan setelah Anda menekan Simpan.`
                    : photo.removed
                      ? 'Foto akan dihapus setelah Anda menekan Simpan.'
                      : ''}
            </p>
            <InputError message={photo.error ?? serverError} />
            <p className="text-caption text-muted-foreground">
                JPG, PNG, atau WebP. Foto dikecilkan dan dikompres otomatis; data lokasi di dalam foto dihapus.
            </p>
        </fieldset>
    );
}

type Taken = { id: number; name: string };

/** PF-BARCODE-ADD / REMOVE: chips held in the form, checked against the catalog before they join the list. */
function BarcodeField({
    barcodes,
    productId,
    canManage,
    onChange,
    serverErrors,
}: {
    barcodes: string[];
    productId: number | null;
    canManage: boolean;
    onChange: (next: (current: string[]) => string[]) => void;
    serverErrors: { code: string | null; message: string }[];
}) {
    const [value, setValue] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [taken, setTaken] = useState<Taken | null>(null);
    const [checking, setChecking] = useState(false);
    const inputRef = useRef<HTMLInputElement>(null);

    const reject = (message: string) => {
        setTaken(null);
        setError(message);
    };

    const add = async () => {
        const code = value.trim();
        if (code === '' || checking) return;
        setError(null);
        setTaken(null);
        if (code.length > BARCODE_MAX) return reject(`Barcode maksimal ${BARCODE_MAX} karakter.`);
        if (barcodes.includes(code)) return reject('Barcode ini sudah ada di daftar.');
        if (barcodes.length >= MAX_BARCODES) return reject(`Maksimal ${MAX_BARCODES} barcode per produk.`);

        setChecking(true);
        try {
            const { data } = await getJson<{ product: { id: number; name: string } }>(lookup.url({ query: { code } }));
            if (data.product.id !== productId) {
                setTaken({ id: data.product.id, name: data.product.name });
                setError(`Barcode sudah dipakai oleh ${data.product.name}.`);
                return;
            }
        } catch {
            // 404 means the code is free. Any other failure is left to the server, which checks again on save.
        } finally {
            setChecking(false);
        }
        onChange((current) => (current.includes(code) ? current : [...current, code]));
        setValue('');
        inputRef.current?.focus();
    };

    const remove = (code: string) => {
        const index = barcodes.indexOf(code);
        onChange((current) => current.filter((c) => c !== code));
        toast(`Barcode ${code} dihapus.`, {
            duration: 6000,
            action: {
                label: 'Urungkan',
                onClick: () =>
                    onChange((current) => {
                        if (current.includes(code)) return current;
                        const next = [...current];
                        next.splice(Math.min(index, next.length), 0, code);
                        return next;
                    }),
            },
        });
        inputRef.current?.focus();
    };

    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key !== 'Enter') return;
        // A scanner ends with Enter: add the code and never submit the product form.
        e.preventDefault();
        void add();
    };

    return (
        <fieldset className="grid gap-2">
            <legend className="mb-1 text-sm font-medium">Barcode</legend>
            <div className="flex gap-2">
                <Input
                    ref={inputRef}
                    name="barcode"
                    data-action="PF-BARCODE-ADD"
                    aria-label="Scan atau ketik barcode"
                    placeholder="Scan atau ketik barcode"
                    value={value}
                    onChange={(e) => {
                        setValue(e.target.value);
                        setError(null);
                        setTaken(null);
                    }}
                    onKeyDown={onKeyDown}
                    aria-invalid={error ? true : undefined}
                    aria-describedby={error ? 'barcode-error' : undefined}
                    maxLength={BARCODE_MAX + 16}
                    inputMode="text"
                    enterKeyHint="done"
                    autoComplete="off"
                    autoCapitalize="none"
                    spellCheck={false}
                />
                <Button
                    type="button"
                    variant="outline"
                    data-action="PF-BARCODE-ADD"
                    disabled={checking || value.trim() === ''}
                    onClick={() => void add()}
                >
                    {checking ? <Spinner /> : <Plus aria-hidden />}
                    Tambah
                </Button>
            </div>
            {error && (
                <p id="barcode-error" role="alert" className="text-sm text-destructive">
                    {taken && canManage ? (
                        <>
                            Barcode sudah dipakai oleh{' '}
                            <Link
                                href={edit.url({ product: taken.id })}
                                data-action="PF-BARCODE-ADD"
                                className="font-medium underline underline-offset-4"
                            >
                                {taken.name}
                            </Link>
                            .
                        </>
                    ) : (
                        error
                    )}
                </p>
            )}
            {barcodes.length > 0 && (
                <ul className="flex flex-wrap gap-2" aria-label="Daftar barcode">
                    {barcodes.map((code) => (
                        <li
                            key={code}
                            className="flex min-h-9 items-center rounded-md border bg-secondary pl-3 text-sm pointer-coarse:min-h-11"
                        >
                            <span className="tabular break-all">{code}</span>
                            <button
                                type="button"
                                data-action="PF-BARCODE-REMOVE"
                                aria-label={`Hapus barcode ${code}`}
                                onClick={() => remove(code)}
                                className="inline-flex size-9 items-center justify-center rounded-md text-muted-foreground pointer-coarse:size-11 [@media(hover:hover)]:hover:text-foreground"
                            >
                                <X className="size-4" aria-hidden />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            {serverErrors.map((e) => (
                <InputError key={`${e.code}-${e.message}`} message={e.code ? `${e.code}: ${e.message}` : e.message} />
            ))}
            <p className="text-caption text-muted-foreground">
                Enter menambahkan barcode ke daftar. Barcode disimpan setelah Anda menekan Simpan.
            </p>
        </fieldset>
    );
}

function blank(units: Unit[], defaults: Props['defaults']): ProductData {
    return {
        name: '',
        code: '',
        category_id: defaults?.categoryId ? String(defaults.categoryId) : '',
        unit_id: String(defaults?.unitId ?? units[0]?.id ?? ''),
        price: '',
        min_stock: '0',
        track_stock: true,
        is_sellable: true,
        barcodes: [],
        packs: [],
    };
}

function initial(product: EditableProduct | null, units: Unit[], defaults: Props['defaults']): ProductData {
    if (!product) return blank(units, defaults);
    return {
        name: product.name,
        code: product.code,
        category_id: product.categoryId ? String(product.categoryId) : '',
        unit_id: String(product.unitId),
        price: String(product.price),
        min_stock: qtyToInput(product.minStockMilli),
        track_stock: product.trackStock,
        is_sellable: product.isSellable,
        barcodes: product.barcodes.map((b) => b.code),
        packs: packRows(product.packs),
    };
}

function ProductActions({
    product,
    canManage,
    canStock,
}: {
    product: EditableProduct;
    canManage: boolean;
    canStock: boolean;
}) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();

    return (
        <section aria-labelledby="product-actions" className="mt-8 grid gap-3 border-t pt-6">
            <h2 id="product-actions" className="text-base font-semibold">
                Tindakan produk
            </h2>
            <ErrorAlert message={error} />
            <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap">
                {canManage && (
                    <Button
                        type="button"
                        variant="outline"
                        data-action="PF-TOGGLE"
                        disabled={busy}
                        onClick={() => {
                            setError(undefined);
                            router.post(
                                toggle.url({ product: product.id }),
                                {},
                                {
                                    preserveScroll: true,
                                    onStart: () => setBusy(true),
                                    onError: (errors) => {
                                        // BR-21: a product holding stock answers on `product` (KASIR-GAP-014).
                                        const e = errors as Record<string, string | undefined>;
                                        setError(e.product ?? e.form ?? 'Gagal menyimpan.');
                                    },
                                    onFinish: () => setBusy(false),
                                },
                            );
                        }}
                        className={cn('w-full sm:w-auto', product.isActive && 'border-destructive text-destructive')}
                    >
                        {busy && <Spinner />}
                        {product.isActive ? 'Nonaktifkan produk' : 'Aktifkan produk'}
                    </Button>
                )}
                {canStock && (
                    <Button asChild variant="outline" className="w-full sm:w-auto">
                        <Link href={stockItem.url({ product: product.id })} data-action="PF-STOCK">
                            Lihat kartu stok
                        </Link>
                    </Button>
                )}
            </div>
        </section>
    );
}

function ProductFormBody({ product, defaults, units, categories }: Props) {
    const can = useCan();
    const canPrice = can('products.price');
    const canManage = can('products.manage');
    const editing = product !== null;

    const form = useForm<ProductData>(initial(product, units, defaults));
    const photo = usePhoto();
    const ref = useRef<HTMLFormElement>(null);
    const nameRef = useRef<HTMLInputElement>(null);
    const uuid = useRef('');
    const [pendingBarcode, setPendingBarcode] = useState<string | null>(null);

    const errors = form.errors as Record<string, string | undefined>;
    const unit = units.find((u) => String(u.id) === form.data.unit_id);
    const allowsDecimal = unit?.allowsDecimal ?? false;
    const formError = errors.form ?? errors.version;

    const barcodeErrors = Object.entries(errors)
        .filter(([key]) => key === 'barcodes' || key.startsWith('barcodes.'))
        .map(([key, message]) => {
            const n = key.startsWith('barcodes.') ? Number(key.slice('barcodes.'.length)) : null;
            return { code: n !== null ? (form.data.barcodes[n] ?? null) : null, message: message ?? '' };
        });

    const submit = (next: boolean) => {
        const d = form.data;
        form.clearErrors();
        setPendingBarcode(null);

        let hasError = false;
        let price: number | null = null;
        if (canPrice) {
            price = d.price.trim() === '' ? 0 : parseMoney(d.price);
            if (price === null || price < 0) {
                form.setError('price', 'Harga jual harus berupa angka rupiah, misalnya 12500.');
                hasError = true;
            }
        }
        const minStock = d.min_stock.trim() === '' ? 0 : parseQty(d.min_stock, allowsDecimal);
        if (minStock === null || minStock < 0) {
            form.setError(
                'min_stock',
                allowsDecimal || !/[.,]/.test(d.min_stock)
                    ? 'Stok minimum harus berupa angka, misalnya 5.'
                    : 'Satuan ini tidak memakai desimal.',
            );
            hasError = true;
        }
        if (hasError) {
            focusFirstError(ref.current);
            return;
        }

        const newPhoto = photo.picked?.file ?? null;
        const spoof = editing && newPhoto !== null;
        if (!editing && !uuid.current) uuid.current = crypto.randomUUID();

        form.transform((data) => ({
            name: data.name,
            code: data.code,
            category_id: data.category_id === '' ? null : Number(data.category_id),
            unit_id: Number(data.unit_id),
            ...(canPrice && price !== null ? { price } : {}),
            min_stock_milli: minStock ?? 0,
            track_stock: data.track_stock,
            is_sellable: data.is_sellable,
            barcodes: data.barcodes,
            sync_packs: true,
            packs: packPayload(data.packs),
            ...(newPhoto ? { photo: newPhoto } : {}),
            ...(photo.removed && !newPhoto ? { remove_photo: true } : {}),
            ...(editing ? { version: product.version } : { client_uuid: uuid.current }),
            ...(!editing && next ? { next: 1 } : {}),
            ...(spoof ? { _method: 'put' } : {}),
        }));

        const options = {
            preserveScroll: true,
            forceFormData: newPhoto !== null,
            onError: () => {
                if (!editing) uuid.current = '';
                focusFirstError(ref.current);
            },
        };

        if (!editing) {
            form.post(store.url(), {
                ...options,
                onSuccess: () => {
                    uuid.current = '';
                    if (next) {
                        // The server opens a fresh create page; keep unit and category here as well, in case state survives.
                        const keep = {
                            unitId: Number(d.unit_id),
                            categoryId: d.category_id ? Number(d.category_id) : null,
                        };
                        form.setData(blank(units, keep));
                        photo.reset();
                        window.requestAnimationFrame(() => nameRef.current?.focus());
                    }
                },
            });
            return;
        }

        const url = update.url({ product: product.id });
        if (spoof) form.post(url, { ...options, onSuccess: () => photo.reset() });
        else form.put(url, { ...options, onSuccess: () => photo.reset() });
    };

    /** A barcode typed but not added would be lost silently: ask for Tambah first. */
    const barcodePending = (): boolean => {
        const field = ref.current?.querySelector<HTMLInputElement>('input[name="barcode"]');
        if (!field || field.value.trim() === '') return false;
        setPendingBarcode('Tekan Tambah untuk memasukkan barcode ini ke daftar, atau hapus isinya.');
        field.focus();
        return true;
    };

    const onSubmit = (e: FormEvent) => {
        e.preventDefault();
        if (form.processing || photo.busy || barcodePending()) return;
        submit(false);
    };

    const title = editing ? 'Ubah produk' : 'Tambah produk';
    const disabled = form.processing || photo.busy;

    return (
        <PageBody width="form">
            <Head title={title} />
            <Link
                href={index.url()}
                data-action="PF-BACK"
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
                            {product.code}
                            {!product.isActive && (
                                <Badge className="border-transparent bg-muted text-muted-foreground">Nonaktif</Badge>
                            )}
                        </span>
                    ) : undefined
                }
            />

            <form ref={ref} onSubmit={onSubmit} noValidate className="grid gap-5" data-action="PF-SAVE">
                <PhotoField saved={product?.photo?.card ?? null} photo={photo} serverError={errors.photo} />

                <Field label="Nama produk" error={form.errors.name}>
                    <Input
                        ref={nameRef}
                        name="name"
                        data-action="PF-SAVE"
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={120}
                        autoComplete="off"
                    />
                </Field>

                <Field
                    label="Kode"
                    error={form.errors.code}
                    helper={editing ? undefined : 'Kosongkan untuk kode otomatis (P000123).'}
                >
                    <Input
                        name="code"
                        data-action="PF-SAVE"
                        value={form.data.code}
                        onChange={(e) => form.setData('code', e.target.value)}
                        maxLength={30}
                        autoCapitalize="none"
                        autoComplete="off"
                        spellCheck={false}
                    />
                </Field>

                <div className="grid gap-5 md:grid-cols-2">
                    <div className="grid gap-1">
                        <Field label="Kategori" error={form.errors.category_id}>
                            <select
                                name="category_id"
                                data-action="PF-SAVE"
                                className={selectClass}
                                value={form.data.category_id}
                                onChange={(e) => form.setData('category_id', e.target.value)}
                            >
                                <option value="">Tanpa kategori</option>
                                {categories.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </Field>
                        {can('categories.manage') && (
                            <CategoryNewDialog onCreated={(id) => form.setData('category_id', String(id))} />
                        )}
                    </div>
                    <Field
                        label="Satuan"
                        error={form.errors.unit_id}
                        helper={
                            product?.unitLocked
                                ? 'Satuan tidak bisa diubah karena produk ini sudah punya transaksi.'
                                : undefined
                        }
                    >
                        <select
                            name="unit_id"
                            data-action="PF-SAVE"
                            className={selectClass}
                            value={form.data.unit_id}
                            disabled={product?.unitLocked}
                            onChange={(e) => form.setData('unit_id', e.target.value)}
                        >
                            {units.map((u) => (
                                <option key={u.id} value={u.id}>
                                    {u.name} ({u.code})
                                </option>
                            ))}
                        </select>
                    </Field>
                </div>

                <div className="grid gap-5 md:grid-cols-2">
                    {canPrice ? (
                        <Field
                            label="Harga jual"
                            error={form.errors.price}
                            helper="Kosongkan atau isi 0 jika belum ada harga."
                        >
                            <Input
                                name="price"
                                data-action="PF-SAVE"
                                value={form.data.price}
                                onChange={(e) => form.setData('price', e.target.value)}
                                inputMode="numeric"
                                enterKeyHint="next"
                                autoComplete="off"
                                placeholder="Rp"
                            />
                        </Field>
                    ) : (
                        <div className="grid gap-1.5">
                            <span className="text-sm font-medium">Harga jual</span>
                            <p className="tabular text-base md:text-sm">
                                {product
                                    ? product.price > 0
                                        ? formatMoney(product.price)
                                        : 'Belum ada harga'
                                    : 'Belum ada harga'}
                            </p>
                            <p className="text-caption text-muted-foreground">
                                Harga hanya bisa diubah pengguna dengan izin harga.
                            </p>
                        </div>
                    )}
                    <Field
                        label={unit ? `Stok minimum (${unit.code})` : 'Stok minimum'}
                        error={form.errors.min_stock ?? errors.min_stock_milli}
                        helper="Stok sama atau di bawah angka ini ditandai Menipis."
                    >
                        <Input
                            name="min_stock"
                            data-action="PF-SAVE"
                            value={form.data.min_stock}
                            onChange={(e) => form.setData('min_stock', e.target.value)}
                            inputMode={allowsDecimal ? 'decimal' : 'numeric'}
                            enterKeyHint="done"
                            autoComplete="off"
                        />
                    </Field>
                </div>

                <fieldset className="grid gap-2">
                    <legend className="mb-1 text-sm font-medium">Pengaturan</legend>
                    <label
                        data-compact-ok
                        className="flex min-h-14 cursor-pointer items-start gap-3 rounded-[10px] border bg-background p-3"
                    >
                        <Checkbox
                            data-action="PF-SAVE"
                            checked={form.data.track_stock}
                            onCheckedChange={(v) => form.setData('track_stock', v === true)}
                            className="mt-0.5 size-5"
                        />
                        <span className="min-w-0">
                            <span className="block text-sm font-medium">Lacak stok</span>
                            <span className="text-caption block text-muted-foreground">
                                Matikan untuk jasa atau barang tanpa hitungan stok.
                            </span>
                        </span>
                    </label>
                    <label
                        data-compact-ok
                        className="flex min-h-14 cursor-pointer items-start gap-3 rounded-[10px] border bg-background p-3"
                    >
                        <Checkbox
                            data-action="PF-SAVE"
                            checked={form.data.is_sellable}
                            onCheckedChange={(v) => form.setData('is_sellable', v === true)}
                            className="mt-0.5 size-5"
                        />
                        <span className="min-w-0">
                            <span className="block text-sm font-medium">Dijual di Kasir</span>
                            <span className="text-caption block text-muted-foreground">
                                Matikan untuk barang yang hanya dicatat stoknya.
                            </span>
                        </span>
                    </label>
                </fieldset>

                <BarcodeField
                    barcodes={form.data.barcodes}
                    productId={product?.id ?? null}
                    canManage={canManage}
                    onChange={(fn) => form.setData((d) => ({ ...d, barcodes: fn(d.barcodes) }))}
                    serverErrors={barcodeErrors}
                />
                {pendingBarcode && <InputError message={pendingBarcode} />}

                <PackField
                    rows={form.data.packs}
                    unitCode={unit?.code ?? ''}
                    errors={errors}
                    onChange={(fn) => form.setData((d) => ({ ...d, packs: fn(d.packs) }))}
                />

                <ErrorAlert message={formError} />

                <div className="flex flex-col gap-2 sm:flex-row">
                    <Button type="submit" data-action="PF-SAVE" disabled={disabled} className="w-full sm:w-auto">
                        {form.processing && <Spinner />}
                        {form.processing ? 'Menyimpan…' : 'Simpan'}
                    </Button>
                    {!editing && (
                        <Button
                            type="button"
                            variant="outline"
                            data-action="PF-SAVE-NEXT"
                            disabled={disabled}
                            onClick={() => !barcodePending() && submit(true)}
                            className="w-full sm:w-auto"
                        >
                            Simpan &amp; tambah lagi
                        </Button>
                    )}
                    {editing && <LabelDialog product={product} />}
                </div>
            </form>

            {editing && <ProductActions product={product} canManage={canManage} canStock={can('stock.view')} />}
        </PageBody>
    );
}

/** SCR-PRODUCT-FORM, Tambah / Ubah produk (PF-*). Keyed so create and edit never share state. */
export default function ProductForm(props: Props) {
    return <ProductFormBody key={props.product?.id ?? 'new'} {...props} />;
}

ProductForm.layout = { title: 'Produk' };
