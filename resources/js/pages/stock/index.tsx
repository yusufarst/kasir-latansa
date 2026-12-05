import { Head, Link, router } from '@inertiajs/react';
import { ClipboardCheck, FileText, PackageMinus, PackagePlus, Plus, Search, TriangleAlert } from 'lucide-react';
import { type FormEvent, useEffect, useMemo, useRef, useState } from 'react';

import { DataList } from '@/components/app/data-list';
import { ListEmpty, ListNoMatch } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { type ScanEvent, useScanner } from '@/hooks/use-scanner';
import { loadDevice } from '@/lib/device';
import { formatQtyUnit } from '@/lib/format';
import { getJson } from '@/lib/http';
import { useCan } from '@/lib/permissions';
import { normalizeCode } from '@/lib/scanner';
import { isDialogOpen } from '@/lib/shell';
import { cn } from '@/lib/utils';
import { create as productsCreate } from '@/routes/products';
import { index } from '@/routes/stock';
import { index as countsIndex } from '@/routes/stock/counts';
import { index as documentsIndex } from '@/routes/stock/documents';
import { create as issueCreate } from '@/routes/stock/issue';
import { show } from '@/routes/stock/items';
import { create as receiveCreate } from '@/routes/stock/receive';

type State = 'ok' | 'low' | 'negative' | 'empty';
type Row = {
    id: number;
    code: string;
    name: string;
    photo: string | null;
    unit: string;
    qtyMilli: number;
    minMilli: number;
    active: boolean;
    state: State;
};
type Page = { from: number; total: number; data: Row[]; nextPage: number | null };
type Filter = 'low' | 'negative' | 'empty';
type Filters = { q: string; filter: Filter | null };
type Counts = Record<Filter, number>;

type Props = {
    stock: Page;
    filters: Filters;
    counts: Counts;
    scanMiss: string | null;
    outletName: string | null;
};

const CHIPS: { key: Filter | null; label: string }[] = [
    { key: null, label: 'Semua' },
    { key: 'low', label: 'Menipis' },
    { key: 'negative', label: 'Minus' },
    { key: 'empty', label: 'Habis' },
];

const STATE_WORD: Record<State, string | null> = { ok: null, low: 'Menipis', negative: 'Minus', empty: 'Habis' };

function toQuery(filters: Filters, extra: Record<string, string> = {}): Record<string, string> {
    const query: Record<string, string> = {};
    if (filters.q) query.q = filters.q;
    if (filters.filter) query.filter = filters.filter;
    return { ...query, ...extra };
}

function StateBadge({ state }: { state: State }) {
    const word = STATE_WORD[state];
    if (!word) return null;
    return (
        <Badge
            className={cn(
                'border-transparent',
                state === 'low' ? 'bg-warning-tint text-warning' : 'bg-destructive-tint text-destructive',
            )}
        >
            {word}
        </Badge>
    );
}

/** Phone second line of W-09: "min 60 · menipis". */
function phoneSecondary(r: Row) {
    const word = STATE_WORD[r.state];
    return (
        <>
            {r.minMilli > 0 ? `min ${formatQtyUnit(r.minMilli, r.unit)}` : r.code}
            {word && (
                <span className={cn('ml-1 font-medium', r.state === 'low' ? 'text-warning' : 'text-destructive')}>
                    {' · '}
                    {word.toLowerCase()}
                </span>
            )}
            {!r.active && ' · Nonaktif'}
        </>
    );
}

/** SCR-STOCK, Stok (W-09): the action hub with numbered balances, status filters and scan or search. */
export default function StockIndex({ stock, filters, counts, scanMiss, outletName }: Props) {
    const can = useCan();
    const canManage = can('products.manage');
    const device = useMemo(() => loadDevice(), []);
    const scanRef = useRef<HTMLInputElement>(null);

    const [q, setQ] = useState(filters.q);
    const [seenQ, setSeenQ] = useState(filters.q);
    if (filters.q !== seenQ) {
        setSeenQ(filters.q);
        setQ(filters.q);
    }

    // "Muat lebih banyak" appends to the first page; a new result set (filter, search) starts over.
    const [more, setMore] = useState<{ rows: Row[]; next: number | null }>({ rows: [], next: stock.nextPage });
    const [seenStock, setSeenStock] = useState(stock);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    if (stock !== seenStock) {
        setSeenStock(stock);
        setMore({ rows: [], next: stock.nextPage });
        setLoading(false);
        setFailed(false);
    }
    const current = useRef(stock);
    useEffect(() => {
        current.current = stock;
    }, [stock]);

    useEffect(() => {
        const touch = window.matchMedia('(pointer: coarse)').matches;
        if (device.scannerAttached || !touch) scanRef.current?.focus();
    }, [device.scannerAttached]);

    const rows = [...stock.data, ...more.rows];

    const visit = (next: Filters, extra: Record<string, string> = {}) => {
        router.get(index.url({ query: toQuery(next, extra) }), {}, { preserveState: true, replace: true });
    };

    // STOCK-SEARCH: a scanned code goes to the server as an exact lookup (IS-07); typed text only filters.
    useScanner({
        gapMs: device.burstGapMs,
        onIgnored: () => undefined,
        onScan: (event: ScanEvent) => {
            const norm = normalizeCode(event.raw);
            if (!norm.ok || isDialogOpen()) return;
            setQ(norm.code);
            visit({ ...filters, q: norm.code }, { scan: '1' });
        },
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        visit({ ...filters, q: q.trim() });
    };

    const clearSearch = () => {
        setQ('');
        visit({ ...filters, q: '' });
    };

    const loadMore = async () => {
        if (more.next === null || loading) return;
        const origin = stock;
        setLoading(true);
        setFailed(false);
        try {
            const { data } = await getJson<Page>(index.url({ query: toQuery(filters, { page: String(more.next) }) }));
            if (current.current !== origin) return;
            setMore((m) => ({ rows: [...m.rows, ...data.data], next: data.nextPage }));
        } catch {
            if (current.current === origin) setFailed(true);
        } finally {
            if (current.current === origin) setLoading(false);
        }
    };

    return (
        <PageBody width="full">
            <Head title="Stok" />
            <PageHeader
                title="Stok"
                context={[outletName, `${stock.total} produk`].filter(Boolean).join(' · ')}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <Link href={documentsIndex.url()} data-action="STOCK-DOCS">
                                <FileText aria-hidden />
                                Riwayat dokumen
                            </Link>
                        </Button>
                        {can('stock.issue') && (
                            <Button asChild variant="outline">
                                <Link href={issueCreate.url()} data-action="STOCK-ISSUE">
                                    <PackageMinus aria-hidden />
                                    Keluarkan
                                </Link>
                            </Button>
                        )}
                        {can('stock.count') && (
                            <Button asChild variant="outline">
                                <Link href={countsIndex.url()} data-action="STOCK-COUNT">
                                    <ClipboardCheck aria-hidden />
                                    Hitung
                                </Link>
                            </Button>
                        )}
                        {can('stock.receive') && (
                            <Button asChild>
                                <Link href={receiveCreate.url()} data-action="STOCK-RECEIVE">
                                    <PackagePlus aria-hidden />
                                    Terima barang
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />

            <form role="search" onSubmit={submit} className="mb-3">
                <div className="relative">
                    <Search
                        className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden
                    />
                    <Input
                        ref={scanRef}
                        name="q"
                        data-scan-field
                        data-action="STOCK-SEARCH"
                        aria-label="Scan atau cari produk"
                        placeholder="Scan atau cari produk"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        maxLength={64}
                        inputMode={device.scannerAttached ? 'none' : 'search'}
                        enterKeyHint="search"
                        autoComplete="off"
                        autoCapitalize="none"
                        spellCheck={false}
                        className="pl-9"
                    />
                </div>
            </form>

            <div role="group" aria-label="Status stok" className="mb-4 flex flex-wrap gap-2">
                {CHIPS.map((chip) => {
                    const active = filters.filter === chip.key;
                    const count = chip.key ? counts[chip.key] : null;
                    return (
                        <Button
                            key={chip.label}
                            type="button"
                            size="sm"
                            variant={active ? 'default' : 'outline'}
                            aria-pressed={active}
                            data-action="STOCK-FILTER"
                            onClick={() => visit({ ...filters, filter: chip.key })}
                        >
                            {chip.label}
                            {count !== null && count > 0 && <span className="tabular">{count}</span>}
                        </Button>
                    );
                })}
            </div>

            {scanMiss !== null && (
                <div
                    role="status"
                    className="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-[10px] border bg-warning-tint p-3 text-sm text-warning"
                >
                    <span className="flex min-w-0 items-center gap-2">
                        <TriangleAlert className="size-4 shrink-0" aria-hidden />
                        <span className="break-all">Barcode {scanMiss} tidak ditemukan.</span>
                    </span>
                    {canManage && (
                        <Button asChild variant="outline" size="sm" className="bg-background text-foreground">
                            <Link href={productsCreate.url()} data-action="PROD-ADD">
                                <Plus aria-hidden />
                                Tambah produk
                            </Link>
                        </Button>
                    )}
                </div>
            )}

            {rows.length === 0 ? (
                scanMiss !== null ? null : filters.q !== '' ? (
                    <ListNoMatch query={filters.q} action="STOCK-SEARCH" onClear={clearSearch} />
                ) : filters.filter !== null ? (
                    <ListEmpty
                        message="Tidak ada produk dengan status ini."
                        action={
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-action="STOCK-FILTER"
                                onClick={() => visit({ ...filters, filter: null })}
                            >
                                Hapus filter
                            </Button>
                        }
                    />
                ) : (
                    <ListEmpty message="Belum ada produk dengan stok yang dicatat." />
                )
            ) : (
                <>
                    <DataList
                        rows={rows}
                        from={stock.from}
                        rowKey={(r) => r.id}
                        href={(r) => show.url({ product: r.id })}
                        openAction="STOCK-OPEN"
                        caption="Daftar stok"
                        columns={[
                            {
                                key: 'name',
                                label: 'Produk',
                                cell: (r) => (
                                    <span className="flex items-center gap-3">
                                        <ProductThumb key={r.photo ?? 'none'} src={r.photo} size={32} />
                                        <span className="block min-w-0">
                                            {r.name}
                                            <span className="block text-xs font-normal text-muted-foreground">
                                                {r.code}
                                                {!r.active && ' · Nonaktif'}
                                            </span>
                                        </span>
                                    </span>
                                ),
                            },
                            {
                                key: 'qty',
                                label: 'Stok',
                                align: 'right',
                                cell: (r) => (
                                    <span className="inline-flex flex-wrap items-center justify-end gap-2">
                                        <StateBadge state={r.state} />
                                        {formatQtyUnit(r.qtyMilli, r.unit)}
                                    </span>
                                ),
                            },
                            {
                                key: 'min',
                                label: 'Minimum',
                                align: 'right',
                                cell: (r) => (r.minMilli > 0 ? formatQtyUnit(r.minMilli, r.unit) : '—'),
                            },
                        ]}
                        phoneRow={(r) => ({
                            leading: <ProductThumb key={r.photo ?? 'none'} src={r.photo} size={40} />,
                            title: r.name,
                            figure: formatQtyUnit(r.qtyMilli, r.unit),
                            secondary: phoneSecondary(r),
                        })}
                    />

                    <div className="flex flex-col items-center gap-2 px-4 py-6">
                        <p className="tabular text-sm text-muted-foreground">
                            Menampilkan {rows.length} dari {stock.total} produk
                        </p>
                        {failed && (
                            <p role="alert" className="text-sm text-destructive">
                                Gagal memuat. Coba lagi.
                            </p>
                        )}
                        {more.next !== null && (
                            <Button
                                type="button"
                                variant="outline"
                                data-action="STOCK-MORE"
                                disabled={loading}
                                onClick={() => void loadMore()}
                                className="w-full sm:w-auto"
                            >
                                {loading && <Spinner />}
                                {loading ? 'Memuat…' : 'Muat lebih banyak'}
                            </Button>
                        )}
                    </div>
                </>
            )}
        </PageBody>
    );
}

StockIndex.layout = { title: 'Stok' };
