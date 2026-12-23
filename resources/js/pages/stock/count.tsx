import { Head, router, usePage } from '@inertiajs/react';
import { X } from 'lucide-react';
import { type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { toast } from 'sonner';

import { ActionBar } from '@/components/app/action-bar';
import { DataList } from '@/components/app/data-list';
import { Field } from '@/components/app/field';
import { ListEmpty, ListFailed, ListLoading } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { QregDialog } from '@/components/qreg/qreg-dialog';
import { Banner } from '@/components/stock/banner';
import { type CountStatus, CountStatusBadge } from '@/components/stock/count-status';
import { type FieldMessage, ProductScanField } from '@/components/stock/product-scan-field';
import { type ServerLine, type SheetRow, useCountSheet } from '@/components/stock/use-count-sheet';
import { useStockCommit } from '@/components/stock/use-stock-commit';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useCatalog } from '@/hooks/use-catalog';
import { useOnline } from '@/hooks/use-online';
import { type ScanEvent, useScanner } from '@/hooks/use-scanner';
import { buildIndex, type CatalogProduct, lookupCode } from '@/lib/catalog';
import { scanStep, signedQty, uncounted } from '@/lib/counting';
import { loadDevice } from '@/lib/device';
import { formatDate, formatDateTime, formatQtyUnit, formatTime } from '@/lib/format';
import { HttpError } from '@/lib/http';
import type { QregCategory, QregReply, QregUnit } from '@/lib/quick-register';
import { normalizeCode } from '@/lib/scanner';
import { isDialogOpen } from '@/lib/shell';
import { playSound } from '@/lib/sound';
import { cn } from '@/lib/utils';
import { cancel, index as countsIndex, post, review } from '@/routes/stock/counts';

type CountInfo = {
    id: number;
    number: string;
    status: CountStatus;
    date: string;
    createdAt: string;
    postedAt: string | null;
    cancelledAt: string | null;
    user: string;
    poster: string | null;
    category: string | null;
    categoryId: number | null;
    /** A draft whose review stage is open: posting is possible and later changes are audited (BR-16). */
    reviewed: boolean;
};

/**
 * A line of the sheet: the counted quantity, the system quantity at the count and the effect (BR-16). The server
 * sends the last four only in the review stage to those who may post, and once the count is posted.
 */
type Line = ServerLine & {
    systemMilli: number | null;
    deltaMilli: number | null;
    currentMilli: number | null;
    afterMilli: number | null;
};

type Props = {
    count: CountInfo;
    lines: Line[];
    focusProduct: number | null;
    can: { edit: boolean; post: boolean; cancel: boolean };
    /** The unit and category lists of the quick registration dialog; null without products.manage (COUNT-REGISTER). */
    qreg: { units: QregUnit[]; categories: QregCategory[] } | null;
};

type PostReply = { document_id: number; number: string; adjusted: number; replayed: boolean };
type ReviewReply = { document_id: number; number: string; replayed: boolean };
type CancelReply = { document_id: number; number: string; status: string; replayed: boolean };

const RELOAD = { only: ['count', 'lines', 'can'] };
const UNCOUNTED_LIMIT = 200;

function timeOf(value: string | null): string | null {
    if (value === null) return null;
    const at = new Date(value);
    return Number.isNaN(at.getTime()) ? null : formatTime(at);
}

/** SCR-COUNT, Lembar hitung: counting with a blind system quantity, then the review of differences (W-11). */
export default function StockCount(props: Props) {
    return props.count.status === 'DRAFT' ? (
        <Sheet key={props.count.id} {...props} />
    ) : (
        <Closed count={props.count} lines={props.lines} />
    );
}

// ---- Counting and review of a draft ----------------------------------------------------------------------------

function Sheet({ count, lines, focusProduct, can, qreg }: Props) {
    const { auth } = usePage().props;
    const me = auth.user?.name ?? '';
    const device = useMemo(() => loadDevice(), []);
    const online = useOnline();
    const scanRef = useRef<HTMLInputElement>(null);

    // Touch devices without a scanner keep the keyboard closed: only refocus where it will not raise it.
    const refocus = useCallback(() => {
        const touch = window.matchMedia('(pointer: coarse)').matches;
        if (device.scannerAttached || !touch) scanRef.current?.focus();
    }, [device.scannerAttached]);

    const sheet = useCountSheet(count.id, lines, me);
    const { products: catalog, failed: catalogFailed, refresh: loadCatalog } = useCatalog({ blind: true });
    const index = useMemo(() => buildIndex(catalog ?? []), [catalog]);
    const countable = useMemo(() => (catalog ?? []).filter((p) => p.trackStock), [catalog]);

    const [step, setStep] = useState<'counting' | 'review'>('counting');
    const [message, setMessage] = useState<FieldMessage | null>(null);
    const [unknown, setUnknown] = useState<string | null>(null);
    const [registering, setRegistering] = useState<string | null>(null);
    const [announce, setAnnounce] = useState('');
    const [scanIgnored, setScanIgnored] = useState(false);
    const ignoredTimer = useRef<number | undefined>(undefined);
    /** The row whose quantity field takes focus once it is rendered (a scan on a device without a scanner). */
    const focusRow = useRef<number | null>(null);
    const [loading, setLoading] = useState<'review' | 'reload' | null>(null);
    const [reviewError, setReviewError] = useState<string | null>(null);
    const [postError, setPostError] = useState<string | null>(null);
    const [short, setShort] = useState<Map<number, number>>(new Map());
    const [uncountedOpen, setUncountedOpen] = useState(false);
    const [cancelOpen, setCancelOpen] = useState(false);
    const [cancelError, setCancelError] = useState<string | null>(null);

    const reviewer = useStockCommit<Record<string, never>, ReviewReply>(() => review.url(count.id));
    const poster = useStockCommit<Record<string, never>, PostReply>(() => post.url(count.id));
    const canceller = useStockCommit<Record<string, never>, CancelReply>(() => cancel.url(count.id));

    useEffect(() => {
        refocus();
    }, [refocus]);

    // ITEM-COUNT opens the sheet with its product: a row waits for the first quantity.
    const focused = useRef(false);
    useEffect(() => {
        if (focusProduct === null || focused.current || !catalog) return;
        focused.current = true;
        const url = new URL(window.location.href);
        url.searchParams.delete('product');
        window.history.replaceState(window.history.state, '', url.pathname + url.search);
        const product = catalog.find((p) => p.id === focusProduct && p.trackStock);
        if (!product) return;
        sheet.addEmpty({
            productId: product.id,
            code: product.code,
            name: product.name,
            photo: product.photo,
            unit: product.unit,
            allowsDecimal: product.allowsDecimal,
        });
        focusRow.current = product.id;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [catalog, focusProduct]);

    useEffect(() => {
        if (focusRow.current === null) return;
        const el = document.getElementById(`count-qty-${focusRow.current}`) as HTMLInputElement | null;
        if (!el) return;
        focusRow.current = null;
        el.focus();
        el.select();
        el.scrollIntoView({ block: 'nearest' });
    }, [sheet.rows]);

    const counted = useMemo(() => new Set(sheet.rows.map((r) => r.productId)), [sheet.rows]);
    const waiting = useMemo(
        () => (catalog ? uncounted(catalog, count.categoryId, counted) : []),
        [catalog, count.categoryId, counted],
    );

    // ---- Scan routing (IS-05…IS-18) -----------------------------------------------------------------------------
    const unknownCode = (code: string) => {
        setUnknown(code);
        setMessage({ text: `Barcode ${code} belum terdaftar.`, tone: 'error' });
        playSound('error');
    };

    const addProduct = (product: CatalogProduct, packId: number | null) => {
        if (!product.trackStock) {
            setMessage({ text: `Stok ${product.name} tidak dicatat.`, tone: 'error' });
            playSound('error');
            return;
        }
        const value = sheet.addScan(
            {
                productId: product.id,
                code: product.code,
                name: product.name,
                photo: product.photo,
                unit: product.unit,
                allowsDecimal: product.allowsDecimal,
            },
            scanStep(product, packId),
        );
        setMessage(null);
        setAnnounce(`${product.name}, jumlah ${value}`);
        playSound('success');
        // A device without a scanner moves on to typing the total (docs/04 §9.1); a scanner keeps the scan field.
        if (device.scannerAttached) refocus();
        else focusRow.current = product.id;
    };

    // COUNT-REGISTER: SCR-QREG with an optional price (R6); the registered product joins the count like a scan.
    const afterRegister = async (reply: QregReply) => {
        setRegistering(null);
        setUnknown(null);
        setMessage(null);
        const fresh = await loadCatalog();
        const hit = fresh && reply.barcode ? lookupCode(buildIndex(fresh), reply.barcode) : null;
        if (hit) addProduct(hit.product, hit.pack?.id ?? null);
        else {
            setMessage({
                text: `${reply.name} sudah terdaftar, tetapi belum bisa ditambahkan. Muat ulang halaman.`,
                tone: 'warning',
            });
            refocus();
        }
    };

    const handleCode = async (code: string) => {
        if (!catalog) {
            setMessage({ text: 'Katalog masih dimuat. Coba lagi sebentar.', tone: 'warning' });
            return;
        }
        let hit = lookupCode(index, code);
        if (!hit) {
            const fresh = await loadCatalog();
            hit = fresh ? lookupCode(buildIndex(fresh), code) : null;
        }
        if (hit) addProduct(hit.product, hit.pack?.id ?? null);
        else unknownCode(code);
    };

    const flashIgnored = () => {
        setScanIgnored(true);
        window.clearTimeout(ignoredTimer.current);
        ignoredTimer.current = window.setTimeout(() => setScanIgnored(false), 4000);
    };

    useScanner({
        enabled: step === 'counting' && !cancelOpen && !uncountedOpen,
        gapMs: device.burstGapMs,
        onIgnored: flashIgnored,
        onScan: (event: ScanEvent) => {
            const norm = normalizeCode(event.raw);
            if (!norm.ok) {
                if (norm.error) {
                    setMessage({ text: norm.error, tone: 'error' });
                    playSound('error');
                }
                return;
            }
            if (isDialogOpen()) {
                flashIgnored();
                return;
            }
            void handleCode(norm.code);
        },
    });

    const typedExact = (text: string): boolean => {
        const norm = normalizeCode(text);
        if (!norm.ok || !catalog) return false;
        const hit = lookupCode(index, norm.code);
        if (!hit) return false;
        addProduct(hit.product, hit.pack?.id ?? null);
        return true;
    };

    // ---- Rows -----------------------------------------------------------------------------------------------------
    const removeRow = async (row: SheetRow) => {
        try {
            const removed = await sheet.remove(row.productId);
            if (!removed) return;
            toast('Dihapus', {
                description: row.name,
                duration: 6000,
                action: { label: 'Urungkan', onClick: () => sheet.restore(removed) },
            });
            refocus();
        } catch (e) {
            toast.error(
                e instanceof HttpError && e.status !== 0 ? e.message : 'Koneksi terputus. Baris belum dihapus.',
            );
        }
    };

    /** The page data again: the other counters' changes for a stale line, the figures of the review. */
    const reload = (kind: 'review' | 'reload') => {
        setLoading(kind);
        setReviewError(null);
        router.reload({
            ...RELOAD,
            onSuccess: (page) => {
                sheet.mergeServer((page.props as unknown as Props).lines);
                if (kind === 'review') setStep('review');
            },
            onNetworkError: () => setReviewError('Koneksi terputus. Coba lagi.'),
            onFinish: () => setLoading(null),
        });
    };

    /** COUNT-REVIEW: the server opens the review stage first; only then does the page data carry the differences. */
    const startReview = async () => {
        setReviewError(null);
        if (!count.reviewed) {
            setLoading('review');
            const out = await (reviewer.state === 'locked' ? reviewer.check() : reviewer.submit({}));
            if (out.kind !== 'success') {
                setLoading(null);
                if (out.kind === 'rejected') {
                    const e = out.error as HttpError;
                    const field = (e.body?.fields as Record<string, string[]> | undefined)?.lines?.[0];
                    setReviewError(field ?? e.message);
                    if (e.code === 'DOCUMENT_STATE') router.reload({ ...RELOAD });
                } else if (out.kind !== 'ignored') setReviewError('Koneksi terputus. Coba lagi.');
                return;
            }
        }
        reload('review');
    };

    const reviewBlocked = ((): string | null => {
        if (!can.post) return 'Peninjauan dan posting dilakukan oleh pengguna yang berizin posting hitung stok.';
        if (sheet.rows.length === 0) return 'Belum ada barang yang dihitung.';
        if (sheet.rows.some((r) => r.status === 'new' || r.status === 'error')) return 'Lengkapi jumlah yang ditandai.';
        if (sheet.rows.some((r) => r.status === 'stale')) return 'Ada baris yang berubah. Muat ulang dulu.';
        if (sheet.retrying) return 'Belum tersimpan. Mencoba lagi.';
        if (!sheet.allSaved) return 'Menyimpan…';
        if (!online) return 'Menunggu koneksi';
        return null;
    })();

    // ---- Post and cancel (C-08, C-09) -------------------------------------------------------------------------
    const doPost = async () => {
        if (poster.busy || !online) return;
        setPostError(null);
        setShort(new Map());
        const out = await poster.submit({});
        switch (out.kind) {
            case 'success':
                playSound('success');
                toast.success(`${out.result.number} diposting. ${out.result.adjusted} produk disesuaikan.`);
                router.reload({ ...RELOAD });
                return;
            case 'not-recorded':
                setPostError('Belum tercatat. Coba lagi.');
                return;
            case 'unknown':
                setPostError(
                    'Koneksi terputus. Belum diketahui apakah penyesuaian sudah tercatat. Pilih Posting penyesuaian lagi.',
                );
                playSound('warning');
                return;
            case 'rejected': {
                const e = out.error as HttpError;
                playSound('error');
                if (e.code === 'INSUFFICIENT_STOCK') {
                    const list = (e.body?.details?.lines ?? []) as { product_id: number; available_milli: number }[];
                    setShort(new Map(list.map((l) => [l.product_id, l.available_milli])));
                }
                // DOCUMENT_STATE, or a 422 such as a line counted again elsewhere (KASIR-DEF-006): show the sheet as it is now.
                if (e.code === 'DOCUMENT_STATE' || e.status === 422) router.reload({ ...RELOAD });
                const fields = (e.body?.fields ?? {}) as Record<string, string[] | string>;
                const field = fields.lines;
                setPostError(e.status === 422 ? (Array.isArray(field) ? field[0] : (field ?? e.message)) : e.message);
                return;
            }
            default:
                return;
        }
    };

    const doCancel = async () => {
        if (canceller.busy || !online) return;
        setCancelError(null);
        const out = await canceller.submit({});
        switch (out.kind) {
            case 'success':
                toast.success(`${out.result.number} dibatalkan.`);
                router.visit(countsIndex.url());
                return;
            case 'not-recorded':
                setCancelError('Belum tercatat. Coba lagi.');
                return;
            case 'unknown':
                setCancelError('Koneksi terputus. Belum diketahui apakah hitungan sudah dibatalkan. Coba lagi.');
                return;
            case 'rejected': {
                const e = out.error as HttpError;
                setCancelError(e.message);
                // DOCUMENT_STATE, or a 422 such as a line counted again elsewhere (KASIR-DEF-006): show the sheet as it is now.
                if (e.code === 'DOCUMENT_STATE' || e.status === 422) router.reload({ ...RELOAD });
                return;
            }
            default:
                return;
        }
    };

    const saved = timeOf(sheet.lastSaved);
    const status = sheet.retrying ? null : sheet.saving ? 'Menyimpan…' : saved ? `Tersimpan ${saved}` : null;

    // ---- Review -----------------------------------------------------------------------------------------------
    if (step === 'review') {
        const changed = lines.filter((l) => l.deltaMilli !== 0).length;
        return (
            <div className="flex min-h-[calc(100dvh-3.5rem)] flex-col md:min-h-[calc(100dvh-1.25rem)]">
                <Head title={`Tinjau selisih ${count.number}`} />
                <PageBody width="reading" className="w-full flex-1">
                    <PageHeader
                        title={count.number}
                        context={`Tinjau selisih · ${count.category ?? 'Semua kategori'}`}
                    />
                    <div className="grid gap-4">
                        {postError && (
                            <Banner tone="error">
                                <span>{postError}</span>
                            </Banner>
                        )}
                        {poster.state === 'checking' && (
                            <Banner tone="info">
                                <span>Koneksi terputus. Memeriksa apakah sudah tercatat…</span>
                            </Banner>
                        )}
                        <p data-testid="review-summary" className="text-sm">
                            {changed === 0 ? 'Tidak ada selisih.' : `${changed} produk berubah.`} Produk yang tidak
                            dihitung tidak diubah.
                        </p>
                        <div className="min-w-0">
                            <DifferenceTable lines={lines} short={short} showEffect />
                        </div>
                    </div>
                </PageBody>
                <ActionBar>
                    <div className="grid w-full gap-2">
                        {!online && <p className="text-caption text-muted-foreground">Menunggu koneksi</p>}
                        <div className="flex gap-3">
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                data-action="COUNT-BACK"
                                disabled={poster.busy}
                                onClick={() => {
                                    setStep('counting');
                                    setPostError(null);
                                    window.setTimeout(refocus, 0);
                                }}
                            >
                                Kembali
                            </Button>
                            {can.post && (
                                <Button
                                    type="button"
                                    size="lg"
                                    className="flex-1"
                                    data-action="COUNT-POST"
                                    disabled={!online || poster.state === 'sending' || poster.state === 'checking'}
                                    onClick={() => void doPost()}
                                >
                                    {(poster.state === 'sending' || poster.state === 'checking') && <Spinner />}
                                    {poster.state === 'sending'
                                        ? 'Memposting…'
                                        : poster.state === 'checking'
                                          ? 'Memeriksa…'
                                          : poster.state === 'locked'
                                            ? 'Periksa lagi'
                                            : 'Posting penyesuaian'}
                                </Button>
                            )}
                        </div>
                    </div>
                </ActionBar>
            </div>
        );
    }

    // ---- Counting ---------------------------------------------------------------------------------------------
    const empty = sheet.rows.length === 0;
    return (
        <div className="flex min-h-[calc(100dvh-3.5rem)] flex-col md:min-h-[calc(100dvh-1.25rem)]">
            <Head title={`Hitung stok ${count.number}`} />
            <PageBody width="reading" className="w-full flex-1">
                <PageHeader
                    title={count.number}
                    context={
                        <>
                            Hitung stok · {count.category ?? 'Semua kategori'}
                            {status && (
                                <span data-testid="save-status" role="status">
                                    {' '}
                                    · {status}
                                </span>
                            )}
                        </>
                    }
                />

                <div className="grid gap-4">
                    {sheet.retrying && (
                        <Banner tone="warning">
                            <span>Belum tersimpan. Mencoba lagi.</span>
                        </Banner>
                    )}
                    {sheet.notice && (
                        <Banner tone={sheet.notice.kind === 'session' ? 'error' : 'warning'}>
                            <span>{sheet.notice.text}</span>
                            {sheet.notice.kind === 'stale' && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className="w-fit bg-background text-foreground"
                                    data-action="COUNT-RELOAD"
                                    disabled={loading !== null}
                                    onClick={() => reload('reload')}
                                >
                                    {loading === 'reload' && <Spinner />}
                                    Muat ulang
                                </Button>
                            )}
                        </Banner>
                    )}
                    {reviewError && (
                        <Banner tone="error">
                            <span>{reviewError}</span>
                        </Banner>
                    )}

                    <ProductScanField
                        inputRef={scanRef}
                        products={countable}
                        disabled={catalog === null}
                        scannerAttached={device.scannerAttached}
                        hint={empty ? 'Scan barang pertama.' : null}
                        message={
                            scanIgnored
                                ? { text: 'Scan diabaikan di kolom ini. Pindah ke kolom scan dulu.', tone: 'warning' }
                                : message
                        }
                        onExact={typedExact}
                        onMiss={unknownCode}
                        onPick={(p) => addProduct(p, null)}
                        onTyping={() => setMessage(null)}
                        action="COUNT-SCAN"
                        label="Scan barang yang dihitung"
                        showStock={false}
                    />

                    {qreg && unknown !== null && message?.text === `Barcode ${unknown} belum terdaftar.` && (
                        <div>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-action="COUNT-REGISTER"
                                aria-label={`Daftarkan ${unknown}`}
                                disabled={!online}
                                onClick={() => setRegistering(unknown)}
                            >
                                Daftarkan
                            </Button>
                        </div>
                    )}

                    <div aria-live="polite" className="sr-only">
                        {announce}
                    </div>

                    {catalog === null && !catalogFailed && <ListLoading rows={3} />}
                    {catalog === null && catalogFailed && (
                        <ListFailed
                            action="COUNT-SCAN"
                            message="Katalog gagal dimuat."
                            onRetry={() => void loadCatalog()}
                        />
                    )}

                    {sheet.rows.length > 0 && (
                        <ul className="grid gap-3" aria-label="Produk yang dihitung">
                            {sheet.rows.map((row) => (
                                <CountRow
                                    key={row.productId}
                                    row={row}
                                    me={me}
                                    onChange={(value) => sheet.setValue(row.productId, value)}
                                    onCommit={() => {
                                        sheet.flush(row.productId);
                                    }}
                                    onEnter={() => {
                                        sheet.flush(row.productId);
                                        refocus();
                                    }}
                                    onRemove={() => void removeRow(row)}
                                />
                            ))}
                        </ul>
                    )}

                    {catalog !== null && (
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-muted-foreground">
                            <span data-testid="count-progress" className="tabular">
                                {sheet.rows.length} dihitung
                            </span>
                            {waiting.length > 0 && (
                                <Button
                                    type="button"
                                    variant="link"
                                    size="sm"
                                    className="h-auto p-0"
                                    data-action="COUNT-UNCOUNTED"
                                    onClick={() => setUncountedOpen(true)}
                                >
                                    {waiting.length} belum dihitung
                                </Button>
                            )}
                        </div>
                    )}
                </div>
            </PageBody>

            <ActionBar>
                <div className="grid w-full gap-2">
                    {reviewBlocked && (
                        <p className="text-caption text-muted-foreground" data-testid="review-blocked">
                            {reviewBlocked}
                        </p>
                    )}
                    {count.reviewed && (
                        <p className="text-caption text-muted-foreground" data-testid="reviewed-note">
                            Selisih sudah ditinjau. Perubahan jumlah tercatat di log aktivitas.
                        </p>
                    )}
                    <div className="flex gap-3">
                        {can.cancel && (
                            <Button
                                type="button"
                                variant="outline"
                                size="lg"
                                data-action="COUNT-CANCEL"
                                onClick={() => {
                                    setCancelError(null);
                                    setCancelOpen(true);
                                }}
                            >
                                Batalkan hitungan
                            </Button>
                        )}
                        {can.post && (
                            <Button
                                type="button"
                                size="lg"
                                className="flex-1"
                                data-action="COUNT-REVIEW"
                                disabled={reviewBlocked !== null || loading !== null}
                                onClick={() => void startReview()}
                            >
                                {loading === 'review' && <Spinner />}
                                Tinjau selisih
                            </Button>
                        )}
                    </div>
                </div>
            </ActionBar>

            {qreg && registering !== null && (
                <QregDialog
                    context="count"
                    code={registering}
                    products={catalog ?? []}
                    units={qreg.units}
                    categories={qreg.categories}
                    onDone={(reply) => void afterRegister(reply)}
                    onBack={() => {
                        setRegistering(null);
                        window.setTimeout(refocus, 0);
                    }}
                />
            )}

            <ResponsiveDialog
                open={uncountedOpen}
                onOpenChange={setUncountedOpen}
                title="Belum dihitung"
                description={`${waiting.length} produk belum dihitung. Produk yang tidak dihitung tidak diubah.`}
            >
                <ul
                    data-testid="uncounted-list"
                    className="grid max-h-[50dvh] gap-1 overflow-y-auto"
                    aria-label="Produk belum dihitung"
                >
                    {waiting.slice(0, UNCOUNTED_LIMIT).map((p) => (
                        <li key={p.id} className="flex items-center gap-3 py-1.5 text-sm">
                            <ProductThumb src={p.photo} size={32} />
                            <span className="min-w-0 flex-1 truncate">{p.name}</span>
                            <span className="text-caption text-muted-foreground">{p.code}</span>
                        </li>
                    ))}
                    {waiting.length > UNCOUNTED_LIMIT && (
                        <li className="py-1.5 text-sm text-muted-foreground">
                            dan {waiting.length - UNCOUNTED_LIMIT} produk lainnya
                        </li>
                    )}
                </ul>
            </ResponsiveDialog>

            <ResponsiveDialog
                open={cancelOpen}
                onOpenChange={setCancelOpen}
                title="Batalkan hitungan?"
                description="Hasil hitung di lembar ini tidak dipakai."
                busy={canceller.busy}
                footer={
                    <>
                        <Button
                            type="button"
                            variant="outline"
                            size="lg"
                            data-action="COUNT-CANCEL"
                            disabled={canceller.busy}
                            onClick={() => setCancelOpen(false)}
                        >
                            Kembali
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            size="lg"
                            data-action="COUNT-CANCEL"
                            disabled={!online || canceller.busy}
                            onClick={() => void doCancel()}
                        >
                            {canceller.busy && <Spinner />}
                            Batalkan hitungan
                        </Button>
                    </>
                }
            >
                {cancelError && (
                    <p role="alert" className="text-sm text-destructive">
                        {cancelError}
                    </p>
                )}
                {!online && <p className="text-sm text-muted-foreground">Menunggu koneksi</p>}
            </ResponsiveDialog>
        </div>
    );
}

/** One counted product: the quantity typed in its unit and the state of its save (COUNT-QTY, COUNT-REMOVE). */
function CountRow({
    row,
    me,
    onChange,
    onCommit,
    onEnter,
    onRemove,
}: {
    row: SheetRow;
    me: string;
    onChange: (value: string) => void;
    onCommit: () => void;
    onEnter: () => void;
    onRemove: () => void;
}) {
    const at = timeOf(row.savedAt);
    const note: ReactNode =
        row.status === 'saved' && at
            ? `Tersimpan ${at}${row.counter && row.counter !== me ? ` oleh ${row.counter}` : ''}`
            : row.status === 'saving' || row.status === 'dirty'
              ? 'Menyimpan…'
              : row.status === 'retry'
                ? 'Belum tersimpan. Mencoba lagi.'
                : row.status === 'new'
                  ? 'Isi jumlah yang dihitung.'
                  : null;
    const problem = row.status === 'stale' || row.status === 'error' ? row.error : null;

    return (
        <li
            id={`count-row-${row.productId}`}
            data-testid="count-line"
            className="rounded-[10px] border bg-card p-3 md:p-4"
        >
            <div className="flex items-start gap-3">
                <ProductThumb src={row.photo} size={40} />
                <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-medium">{row.name}</p>
                    <p className="text-caption truncate text-muted-foreground">{row.code}</p>
                </div>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    data-action="COUNT-REMOVE"
                    aria-label={`Hapus ${row.name}`}
                    disabled={row.status === 'saving'}
                    onClick={onRemove}
                >
                    <X aria-hidden />
                </Button>
            </div>
            <div className="mt-3 grid grid-cols-[minmax(0,9rem)_1fr] items-end gap-3">
                <Field
                    label={
                        <>
                            Dihitung<span className="sr-only"> {row.name}</span>
                        </>
                    }
                    error={problem ?? undefined}
                >
                    <Input
                        id={`count-qty-${row.productId}`}
                        data-action="COUNT-QTY"
                        inputMode={row.allowsDecimal ? 'decimal' : 'numeric'}
                        autoComplete="off"
                        value={row.value}
                        maxLength={12}
                        className="tabular"
                        onChange={(e) => onChange(e.target.value.replace(/[^\d.,]/g, ''))}
                        onBlur={onCommit}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                onEnter();
                            }
                        }}
                    />
                </Field>
                <p className="pb-2 text-sm text-muted-foreground">{row.unit}</p>
            </div>
            {note && (
                <p
                    data-testid="count-line-status"
                    className={cn(
                        'text-caption mt-2',
                        row.status === 'retry' ? 'text-warning' : 'text-muted-foreground',
                    )}
                >
                    {note}
                </p>
            )}
        </li>
    );
}

/**
 * The differences of a count: system at the count, counted, difference and, for a draft, the effect on today's
 * balance. A cancelled count comes without the system quantities (blind count, BR-16): only the counted ones show.
 */
function DifferenceTable({
    lines,
    short,
    showEffect = false,
}: {
    lines: Line[];
    short: Map<number, number>;
    showEffect?: boolean;
}) {
    const rows = useMemo(
        () =>
            [...lines].sort(
                (a, b) => Number(b.deltaMilli !== 0) - Number(a.deltaMilli !== 0) || a.name.localeCompare(b.name, 'id'),
            ),
        [lines],
    );
    const blind = lines.every((l) => l.systemMilli === null);
    const tone = (delta: number) =>
        delta < 0 ? 'text-destructive' : delta > 0 ? 'text-success' : 'text-muted-foreground';
    const system = (l: Line) => (l.systemMilli === null ? '—' : formatQtyUnit(l.systemMilli, l.unit));
    const difference = (l: Line) =>
        l.deltaMilli === null ? (
            '—'
        ) : (
            <span className={cn('font-medium', tone(l.deltaMilli))}>{signedQty(l.deltaMilli)}</span>
        );
    const effect = (l: Line) =>
        showEffect && l.currentMilli !== null && l.afterMilli !== null
            ? `${formatQtyUnit(l.currentMilli, l.unit)} → ${formatQtyUnit(l.afterMilli, l.unit)}`
            : null;
    const problem = (l: Line) =>
        short.has(l.productId)
            ? `Stok ${l.name} tidak cukup. Tersedia ${formatQtyUnit(short.get(l.productId) as number, l.unit)}.`
            : null;

    return (
        <DataList
            rows={rows}
            from={1}
            rowKey={(l) => l.id}
            caption={blind ? 'Hasil hitung stok' : 'Selisih hitung stok'}
            columns={[
                {
                    key: 'name',
                    label: 'Produk',
                    cell: (l) => (
                        <span className="flex items-center gap-3">
                            <ProductThumb key={l.photo ?? 'none'} src={l.photo} size={32} />
                            <span className="block min-w-0">
                                {l.name}
                                <span className="block text-xs font-normal text-muted-foreground">{l.code}</span>
                                {problem(l) && (
                                    <span role="alert" className="block text-xs font-medium text-destructive">
                                        {problem(l)}
                                    </span>
                                )}
                            </span>
                        </span>
                    ),
                },
                ...(blind ? [] : [{ key: 'system', label: 'Sistem', align: 'right' as const, cell: system }]),
                { key: 'counted', label: 'Hitung', align: 'right', cell: (l) => formatQtyUnit(l.countedMilli, l.unit) },
                ...(blind ? [] : [{ key: 'delta', label: 'Beda', align: 'right' as const, cell: difference }]),
                ...(showEffect
                    ? [
                          {
                              key: 'effect',
                              label: 'Stok sekarang',
                              align: 'right' as const,
                              cell: (l: Line) => effect(l) ?? '—',
                          },
                      ]
                    : []),
            ]}
            phoneRow={(l) => ({
                leading: <ProductThumb key={l.photo ?? 'none'} src={l.photo} size={40} />,
                title: l.name,
                figure: blind ? formatQtyUnit(l.countedMilli, l.unit) : difference(l),
                secondary: blind ? (
                    l.code
                ) : (
                    <>
                        Sistem {system(l)} · Hitung {formatQtyUnit(l.countedMilli, l.unit)}
                        {effect(l) && ` · ${effect(l)}`}
                        {problem(l) && <span className="block font-medium text-destructive">{problem(l)}</span>}
                    </>
                ),
            })}
        />
    );
}

// ---- A posted or cancelled count, read only -------------------------------------------------------------------

function Item({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 text-sm break-words">{children}</dd>
        </div>
    );
}

function Closed({ count, lines }: Pick<Props, 'count' | 'lines'>) {
    const posted = count.status === 'POSTED';
    const changed = lines.filter((l) => l.deltaMilli !== 0).length;
    return (
        <PageBody width="reading">
            <Head title={count.number} />
            <PageHeader title={count.number} context={`Hitung stok · ${formatDate(count.date)}`} />
            <dl className="mb-6 grid grid-cols-2 gap-x-4 gap-y-3 rounded-[10px] border p-4 md:grid-cols-3">
                <Item label="Status">
                    <CountStatusBadge status={count.status} />
                </Item>
                <Item label="Kategori">{count.category ?? 'Semua kategori'}</Item>
                <Item label="Dibuat oleh">{count.user}</Item>
                {posted && count.postedAt && (
                    <Item label="Diposting">
                        {formatDateTime(count.postedAt)}
                        {count.poster && ` oleh ${count.poster}`}
                    </Item>
                )}
                {!posted && count.cancelledAt && <Item label="Dibatalkan">{formatDateTime(count.cancelledAt)}</Item>}
            </dl>
            {!posted && <p className="mb-4 text-sm text-muted-foreground">Hasil hitung di lembar ini tidak dipakai.</p>}
            {posted && (
                <p className="mb-4 text-sm" data-testid="posted-summary">
                    {changed} produk disesuaikan. Produk yang tidak dihitung tidak diubah.
                </p>
            )}
            <h2 className="text-title-section mb-2">Baris hitung</h2>
            {lines.length === 0 ? (
                <ListEmpty message="Tidak ada baris hitung." />
            ) : (
                <DifferenceTable lines={lines} short={new Map()} />
            )}
        </PageBody>
    );
}

StockCount.layout = { title: 'Lembar hitung', task: true };
