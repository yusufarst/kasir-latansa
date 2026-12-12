import { Link } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';

import { Field, focusFirstError } from '@/components/app/field';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { type Approver, ApprovalDialog, bindsSignature } from '@/components/approvals/approval-dialog';
import { MoneyInput } from '@/components/pos/money-input';
import { ChoiceChips } from '@/components/sales/choice-chips';
import { selectClass } from '@/components/stock/banner';
import { useStockCommit } from '@/components/stock/use-stock-commit';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { type CatalogProduct, searchProducts } from '@/lib/catalog';
import type { CommitOutcome } from '@/lib/commit';
import { formatMoney } from '@/lib/format';
import type { HttpError } from '@/lib/http';
import { useCan } from '@/lib/permissions';
import {
    NAME_MAX,
    type QregBody,
    type QregCategory,
    type QregContext,
    type QregErrors,
    type QregForm,
    type QregMode,
    type QregReply,
    type QregUnit,
    approvalBinds,
    approvalSummary,
    attachBody,
    defaultQty,
    isDirect,
    mapFields,
    newBody,
    packLabel,
    priceBody,
    submitLabel,
    successMessage,
    validateNew,
    validatePrice,
} from '@/lib/quick-register';
import { cn } from '@/lib/utils';
import { edit as productEdit, quickStore } from '@/routes/products';

type Tab = 'new' | 'attach';
type Notice = { tone: 'info' | 'error'; text: string; productId?: number };

/**
 * SCR-QREG (W-08): register an unknown barcode as a new product (QREG-NEW), attach it to another product or one of
 * its packs (QREG-ATTACH), or fill the missing price of a scanned product (QREG-PRICE, `priceFor`). On the Kasir
 * screen the price and "Jumlah di toko sekarang" are required (BR-32); from Terima and Hitung the price is optional
 * (R6). A Kasir sends the request without a token, the server answers APPROVAL_REQUIRED with the approvers, and the
 * same idempotent commit is sent again with the single-use token after SCR-APPROVAL (RC-06). Enter never submits, so
 * the Enter suffix of a scanner cannot save a half-typed product. Rendered only while open, so every attempt starts
 * with a fresh client_uuid.
 */
export function QregDialog({
    context,
    code,
    priceFor = null,
    products,
    units,
    categories,
    defaultQtyMilli = null,
    onDone,
    onBack,
}: {
    context: QregContext;
    /** The scanned barcode (new and attach), or the code of the product that needs a price. */
    code: string;
    /** Price mode: the scanned product that has no selling price (IS-12). */
    priceFor?: CatalogProduct | null;
    /** The catalog, for the product search of the second tab. */
    products: CatalogProduct[];
    units: QregUnit[];
    categories: QregCategory[];
    /** The pending multiplier of the Kasir screen (IS-10), when there is one. */
    defaultQtyMilli?: number | null;
    onDone: (reply: QregReply) => void;
    onBack: () => void;
}) {
    const can = useCan();
    const online = useOnline();
    const commit = useStockCommit<QregBody, QregReply>(() => quickStore.url());
    const body = useRef<HTMLDivElement>(null);

    const [tab, setTab] = useState<Tab>('new');
    const mode: QregMode = priceFor ? 'price' : tab;
    const [form, setForm] = useState<QregForm>(() => ({
        name: '',
        unitId: (units.find((u) => u.code.toLowerCase() === 'pcs') ?? units[0])?.id ?? null,
        categoryId: null,
        price: null,
        qty: defaultQty(defaultQtyMilli),
    }));
    const [query, setQuery] = useState('');
    const [chosen, setChosen] = useState<CatalogProduct | null>(null);
    const [packId, setPackId] = useState<number>(0);
    const [errors, setErrors] = useState<QregErrors>({});
    const [notice, setNotice] = useState<Notice | null>(null);
    const [stage, setStage] = useState<'form' | 'approve'>('form');
    // A Kasir's approval and the content it was given for (GAP-010): its token is sent only while that content holds.
    const [approval, setApproval] = useState<{ token: string; bound: string } | null>(null);
    const [askers, setAskers] = useState<Approver[]>([]);

    const unit = units.find((u) => u.id === form.unitId);
    const showPrice = context === 'pos' || can('products.price');
    const priceValue = mode === 'new' && !showPrice ? null : form.price;
    const direct = isDirect(can, mode, priceValue);
    const busy = commit.busy;
    const working = commit.state === 'sending' || commit.state === 'checking';
    const patch = (change: Partial<QregForm>) => {
        setForm((f) => ({ ...f, ...change }));
        setErrors({});
        setNotice((n) => (n?.tone === 'error' ? null : n));
    };

    // The contract enables the buttons once the required fields are filled and the device is online.
    let blocked: string | null = null;
    if (mode === 'attach' && chosen === null) blocked = 'Pilih produk.';
    else if (mode === 'new' && form.name.trim() === '') blocked = 'Isi nama produk.';
    else if (mode === 'new' && context === 'pos' && (form.price === null || form.price < 1))
        blocked = 'Isi harga jual.';
    else if (mode === 'price' && (form.price === null || form.price < 1)) blocked = 'Isi harga jual.';
    else if (!online) blocked = 'Menunggu koneksi';

    const finish = (out: CommitOutcome<QregReply>, sent: QregMode) => {
        switch (out.kind) {
            case 'success':
                toast.success(successMessage(sent));
                onDone(out.result);
                return;
            case 'not-recorded':
                setNotice({
                    tone: 'info',
                    text: 'Belum tercatat. Pilih tombol simpan lagi; data yang sama tidak akan tercatat dua kali.',
                });
                return;
            case 'rejected': {
                const e = out.error as HttpError;
                // A refused request never reuses its approval: the next attempt is approved again.
                setApproval(null);
                if (e.code === 'APPROVAL_REQUIRED' || e.code === 'APPROVAL_INVALID') {
                    // RC-06: an approval that expired or was never given is requested again.
                    const given = (e.body?.details as { approvers?: Approver[] } | undefined)?.approvers;
                    if (given) setAskers(given);
                    setNotice(e.code === 'APPROVAL_INVALID' ? { tone: 'error', text: e.message } : null);
                    setStage('approve');
                    return;
                }
                if (e.code === 'BARCODE_TAKEN') {
                    const owner = (e.body?.details as { product_id?: number } | undefined)?.product_id;
                    setErrors({});
                    setNotice({ tone: 'error', text: e.message, productId: owner });
                    return;
                }
                if (e.code === 'VALIDATION') {
                    const mapped = mapFields(e.body?.fields);
                    setErrors(mapped);
                    setNotice(mapped.code ? { tone: 'error', text: mapped.code } : null);
                    focusFirstError(body.current);
                    return;
                }
                setNotice({ tone: 'error', text: e.message });
                return;
            }
            default:
                return;
        }
    };

    // The request the form describes, or the errors that stop it; null when nothing can be sent yet.
    const build = (token: string | null): { request: QregBody } | { errors: QregErrors } | null => {
        if (priceFor) {
            const found = validatePrice(form.price);
            if (found.price) return { errors: found };
            return { request: priceBody(code, context, priceFor.id, form.price as number, token) };
        }
        if (tab === 'attach') {
            if (chosen === null) return null;
            return { request: attachBody(code, context, chosen.id, packId === 0 ? null : packId, token) };
        }
        const found = validateNew({ ...form, price: priceValue }, context, unit);
        if (Object.keys(found).length > 0 || unit === undefined) return { errors: found };
        return { request: newBody(code, context, { ...form, price: priceValue }, unit, token) };
    };
    const current = build(null);
    const binds = current !== null && 'request' in current ? approvalBinds(current.request) : null;
    const signature = binds !== null ? bindsSignature(binds) : null;
    const token = approval !== null && approval.bound === signature ? approval.token : null;

    const send = async (approvalToken: string | null) => {
        if (busy) return;
        const built = build(approvalToken);
        if (built === null) return;
        if ('errors' in built) {
            setErrors(built.errors);
            focusFirstError(body.current);
            return;
        }
        setErrors({});
        setNotice(null);
        finish(await commit.submit(built.request), mode);
    };

    if (stage === 'approve' && binds !== null && signature !== null) {
        const pack = chosen?.packs.find((k) => k.id === packId);
        return (
            <ApprovalDialog
                action="products.quick_register"
                binds={binds}
                summary={approvalSummary(binds, {
                    product: priceFor ? priceFor.name : (chosen?.name ?? null),
                    unit: unit ?? null,
                    pack: pack && chosen ? packLabel(pack.name, pack.factorMilli, chosen.unit) : null,
                })}
                approvers={askers}
                onBack={() => setStage('form')}
                onApproved={(approved) => {
                    setApproval({ token: approved.token, bound: signature });
                    setStage('form');
                    void send(approved.token);
                }}
            />
        );
    }

    const action = mode === 'new' ? 'QREG-NEW' : mode === 'attach' ? 'QREG-ATTACH' : 'QREG-PRICE';
    const results = tab === 'attach' && chosen === null ? searchProducts(products, query, 8) : [];

    const footer = (
        <>
            <Button type="button" variant="outline" size="lg" data-action="QREG-BACK" disabled={busy} onClick={onBack}>
                Kembali
            </Button>
            <Button
                type="button"
                size="lg"
                data-action={action}
                disabled={busy || blocked !== null}
                onClick={() => void send(token)}
                className="w-full md:w-auto"
            >
                {working && <Spinner />}
                {working ? 'Menyimpan…' : submitLabel(mode, direct)}
            </Button>
        </>
    );

    return (
        <ResponsiveDialog
            open
            onOpenChange={(next) => !next && onBack()}
            title={priceFor ? 'Isi harga' : 'Daftarkan barcode'}
            description={priceFor ? `${priceFor.name} belum punya harga jual` : `Barcode ${code} belum terdaftar`}
            busy={busy}
            footer={footer}
        >
            <div ref={body} className="grid gap-4 pt-1">
                {commit.state === 'checking' && (
                    <p role="status" className="text-sm text-warning">
                        Koneksi terputus. Memeriksa apakah sudah tercatat…
                    </p>
                )}
                {commit.state === 'locked' && (
                    <div
                        role="alert"
                        className="grid gap-2 rounded-lg border border-warning/40 bg-warning-tint p-3 text-sm"
                    >
                        <span>Belum bisa memastikan data tercatat. Layar dikunci supaya tidak dobel.</span>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-action={action}
                            className="w-fit bg-background"
                            onClick={() => void commit.check().then((out) => finish(out, mode))}
                        >
                            Periksa lagi
                        </Button>
                    </div>
                )}
                {commit.state === 'idle' && notice && (
                    <p
                        role={notice.tone === 'error' ? 'alert' : 'status'}
                        className={cn(
                            'text-sm',
                            notice.tone === 'error' ? 'text-destructive' : 'text-muted-foreground',
                        )}
                    >
                        {notice.text}
                        {notice.productId !== undefined && can('products.manage') && (
                            <>
                                {' '}
                                <Link
                                    href={productEdit.url({ product: notice.productId })}
                                    data-action="QREG-NEW"
                                    className="font-medium underline underline-offset-4"
                                >
                                    Buka produk
                                </Link>
                            </>
                        )}
                    </p>
                )}

                {!priceFor && (
                    <div role="radiogroup" aria-label="Cara mendaftarkan" className="grid grid-cols-2 gap-2">
                        {(
                            [
                                ['new', 'Produk baru', 'QREG-NEW'],
                                ['attach', 'Tambahkan ke produk lain', 'QREG-ATTACH'],
                            ] as const
                        ).map(([value, label, id]) => (
                            <button
                                key={value}
                                type="button"
                                role="radio"
                                aria-checked={tab === value}
                                data-action={id}
                                disabled={busy}
                                onClick={() => {
                                    setTab(value);
                                    setErrors({});
                                    setNotice(null);
                                }}
                                className={cn(
                                    'min-h-11 rounded-lg border px-3 text-sm font-medium transition-[background-color,border-color,color] duration-[var(--dur-fast)] disabled:opacity-50 md:min-h-9',
                                    tab === value
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'border-input bg-background [@media(hover:hover)]:enabled:hover:bg-accent',
                                )}
                            >
                                {label}
                            </button>
                        ))}
                    </div>
                )}

                {mode === 'new' && (
                    <>
                        <Field label="Nama produk" error={errors.name}>
                            <Input
                                name="name"
                                data-action="QREG-NEW"
                                value={form.name}
                                onChange={(e) => patch({ name: e.target.value })}
                                disabled={busy}
                                maxLength={NAME_MAX}
                                autoComplete="off"
                                autoFocus
                                onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                            />
                        </Field>
                        <div className="grid gap-4 md:grid-cols-2">
                            {showPrice && (
                                <Field
                                    label="Harga jual"
                                    error={errors.price}
                                    helper={
                                        context === 'pos' ? undefined : 'Kosongkan bila harga jual belum diketahui.'
                                    }
                                >
                                    <MoneyInput
                                        name="price"
                                        data-action="QREG-NEW"
                                        amount={form.price}
                                        onAmount={(price) => patch({ price })}
                                        disabled={busy}
                                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                    />
                                </Field>
                            )}
                            <Field label="Satuan" error={errors.unit}>
                                <select
                                    name="unit_id"
                                    data-action="QREG-NEW"
                                    className={selectClass}
                                    value={form.unitId ?? ''}
                                    disabled={busy}
                                    onChange={(e) =>
                                        patch({ unitId: e.target.value === '' ? null : Number(e.target.value) })
                                    }
                                >
                                    {units.map((u) => (
                                        <option key={u.id} value={u.id}>
                                            {u.name} ({u.code})
                                        </option>
                                    ))}
                                </select>
                            </Field>
                        </div>
                        {context === 'pos' && (
                            <Field
                                label="Jumlah di toko sekarang"
                                error={errors.qty}
                                helper="Hitung barang ini di rak dan yang dibawa pelanggan; menjadi stok awal produk."
                            >
                                <Input
                                    name="opening_qty"
                                    data-action="QREG-NEW"
                                    inputMode={unit?.allowsDecimal ? 'decimal' : 'numeric'}
                                    autoComplete="off"
                                    value={form.qty}
                                    onChange={(e) => patch({ qty: e.target.value })}
                                    onFocus={(e) => e.target.select()}
                                    disabled={busy}
                                    onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                />
                            </Field>
                        )}
                        <Field label="Kategori (opsional)">
                            <select
                                name="category_id"
                                data-action="QREG-NEW"
                                className={selectClass}
                                value={form.categoryId ?? ''}
                                disabled={busy}
                                onChange={(e) =>
                                    patch({ categoryId: e.target.value === '' ? null : Number(e.target.value) })
                                }
                            >
                                <option value="">Tanpa kategori</option>
                                {categories.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </Field>
                    </>
                )}

                {mode === 'attach' && (
                    <>
                        {chosen === null ? (
                            <div className="grid gap-2">
                                <Field label="Cari produk" error={errors.product}>
                                    <Input
                                        name="search"
                                        data-action="QREG-ATTACH"
                                        value={query}
                                        onChange={(e) => setQuery(e.target.value)}
                                        disabled={busy}
                                        autoComplete="off"
                                        autoFocus
                                        placeholder="Nama atau kode produk"
                                        onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                                    />
                                </Field>
                                {query.trim().length >= 2 && results.length === 0 && (
                                    <p role="status" className="text-sm text-muted-foreground">
                                        Tidak ada hasil untuk &ldquo;{query.trim()}&rdquo;.
                                    </p>
                                )}
                                {results.length > 0 && (
                                    <ul aria-label="Hasil pencarian" className="divide-y rounded-lg border">
                                        {results.map((p) => (
                                            <li key={p.id}>
                                                <button
                                                    type="button"
                                                    data-action="QREG-ATTACH"
                                                    onClick={() => {
                                                        setChosen(p);
                                                        setPackId(0);
                                                        setErrors({});
                                                        setNotice(null);
                                                    }}
                                                    className="flex min-h-12 w-full items-center justify-between gap-3 px-3 py-2 text-left [@media(hover:hover)]:hover:bg-accent"
                                                >
                                                    <span className="min-w-0">
                                                        <span className="block truncate text-sm font-medium">
                                                            {p.name}
                                                        </span>
                                                        <span className="text-caption block text-muted-foreground">
                                                            {p.code}
                                                        </span>
                                                    </span>
                                                    <span className="tabular shrink-0 text-sm text-muted-foreground">
                                                        {p.price > 0 ? formatMoney(p.price) : '—'}
                                                    </span>
                                                </button>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        ) : (
                            <div className="grid gap-3">
                                <div className="flex items-center justify-between gap-3 rounded-lg border bg-muted/40 px-3 py-2">
                                    <span className="min-w-0">
                                        <span className="block truncate text-sm font-medium">{chosen.name}</span>
                                        <span className="text-caption block text-muted-foreground">{chosen.code}</span>
                                    </span>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        data-action="QREG-ATTACH"
                                        disabled={busy}
                                        onClick={() => setChosen(null)}
                                    >
                                        Ganti
                                    </Button>
                                </div>
                                {chosen.packs.length > 0 && (
                                    <ChoiceChips<number>
                                        label="Barcode ini untuk"
                                        action="QREG-ATTACH"
                                        value={packId}
                                        disabled={busy}
                                        onChange={setPackId}
                                        error={errors.pack}
                                        options={[
                                            { value: 0, label: `Satuan (${chosen.unit})` },
                                            ...chosen.packs.map((k) => ({
                                                value: k.id,
                                                label: packLabel(k.name, k.factorMilli, chosen.unit),
                                            })),
                                        ]}
                                    />
                                )}
                            </div>
                        )}
                    </>
                )}

                {mode === 'price' && (
                    <Field label="Harga jual" error={errors.price}>
                        <MoneyInput
                            name="price"
                            data-action="QREG-PRICE"
                            amount={form.price}
                            onAmount={(price) => patch({ price })}
                            disabled={busy}
                            autoFocus
                            onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                        />
                    </Field>
                )}

                {!direct && (
                    <p className="text-sm text-muted-foreground">
                        Setelah ini, Admin Operasional atau Owner memasukkan PIN untuk menyetujui.
                    </p>
                )}
                {blocked && !busy && <p className="text-sm text-muted-foreground">{blocked}</p>}
            </div>
        </ResponsiveDialog>
    );
}
