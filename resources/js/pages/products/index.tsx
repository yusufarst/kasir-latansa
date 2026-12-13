import { Head, Link, router } from '@inertiajs/react';
import { Plus, Search, TriangleAlert } from 'lucide-react';
import { type FormEvent, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { DataList } from '@/components/app/data-list';
import { ListEmpty, ListNoMatch } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { formatMoney, formatQtyUnit } from '@/lib/format';
import { getJson } from '@/lib/http';
import { useCan } from '@/lib/permissions';
import { cn } from '@/lib/utils';
import { index as categoriesIndex } from '@/routes/categories';
import { create, edit, index, toggle } from '@/routes/products';
import { create as importCreate } from '@/routes/products/import';

type Row = {
    id: number;
    code: string;
    name: string;
    category: string | null;
    unit: string;
    allowsDecimal: boolean;
    price: number;
    stockMilli: number | null;
    minStockMilli: number;
    isActive: boolean;
    isSellable: boolean;
    thumb: string | null;
};

type Page = { from: number; total: number; data: Row[]; nextPage: number | null };
type SortKey = 'name' | 'price' | 'stock';
type Sort = { key: SortKey; dir: 'asc' | 'desc' };
type Filters = {
    q: string;
    category: number | null;
    status: 'active' | 'inactive' | null;
    noprice: boolean;
    nophoto: boolean;
};

type Props = {
    products: Page;
    filters: Filters;
    sort: Sort;
    scanMiss: string | null;
    categories: { id: number; name: string }[];
    outletName: string | null;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-base text-foreground outline-none transition-[border-color] duration-[var(--dur-fast)] focus-visible:border-ring pointer-coarse:h-11 md:text-sm';

/** Scanner burst of docs/04 §9.1 / COMMON §8: at least 4 characters arriving 35 ms apart on average. */
const BURST_MIN_CHARS = 4;
const BURST_MAX_AVG_GAP_MS = 35;
const BURST_BREAK_MS = 100;

function toQuery(filters: Filters, sort: Sort, extra: Record<string, string> = {}): Record<string, string> {
    const query: Record<string, string> = {};
    if (filters.q) query.q = filters.q;
    if (filters.category !== null) query.category = String(filters.category);
    if (filters.status) query.status = filters.status;
    if (filters.noprice) query.noprice = '1';
    if (filters.nophoto) query.nophoto = '1';
    if (sort.key !== 'name' || sort.dir !== 'asc') {
        query.sort = sort.key;
        query.dir = sort.dir;
    }
    return { ...query, ...extra };
}

type StockState = 'minus' | 'out' | 'low' | 'ok' | 'untracked';

function stockState(p: Row): StockState {
    if (p.stockMilli === null) return 'untracked';
    if (p.stockMilli < 0) return 'minus';
    if (p.stockMilli === 0) return 'out';
    if (p.minStockMilli > 0 && p.stockMilli <= p.minStockMilli) return 'low';
    return 'ok';
}

const STOCK_WORD: Record<StockState, string | null> = {
    minus: 'Minus',
    out: 'Habis',
    low: 'Menipis',
    ok: null,
    untracked: null,
};

function StockBadge({ state }: { state: StockState }) {
    const word = STOCK_WORD[state];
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

function StockCell({ p }: { p: Row }) {
    if (p.stockMilli === null) return <span className="text-muted-foreground">—</span>;
    return (
        <span className="inline-flex flex-wrap items-center justify-end gap-2">
            <StockBadge state={stockState(p)} />
            {formatQtyUnit(p.stockMilli, p.unit)}
        </span>
    );
}

function PriceCell({ price }: { price: number }) {
    if (price === 0) {
        return <Badge className="border-transparent bg-warning-tint text-warning">Belum ada harga</Badge>;
    }
    return <>{formatMoney(price)}</>;
}

function StatusBadge({ active }: { active: boolean }) {
    return active ? (
        <Badge className="border-transparent bg-success-tint text-success">Aktif</Badge>
    ) : (
        <Badge className="border-transparent bg-muted text-muted-foreground">Nonaktif</Badge>
    );
}

/** Secondary phone line: "code · stock", the stock state spelled out, then Nonaktif. */
function phoneSecondary(p: Row) {
    const state = stockState(p);
    const word = STOCK_WORD[state];
    return (
        <>
            {p.code}
            {p.stockMilli !== null && (
                <>
                    {' · '}
                    {formatQtyUnit(p.stockMilli, p.unit)}
                    {word && (
                        <span className={cn('ml-1 font-medium', state === 'low' ? 'text-warning' : 'text-destructive')}>
                            {word}
                        </span>
                    )}
                </>
            )}
            {!p.isActive && ' · Nonaktif'}
        </>
    );
}

/** SCR-PRODUCTS, Produk: scan or search, filters, server sort, numbered rows with thumbnails, load more. */
export default function ProductsIndex({ products, filters, sort, scanMiss, categories }: Props) {
    const can = useCan();
    const canManage = can('products.manage');

    const [q, setQ] = useState(filters.q);
    const [seenQ, setSeenQ] = useState(filters.q);
    if (filters.q !== seenQ) {
        setSeenQ(filters.q);
        setQ(filters.q);
    }

    // "Muat lebih banyak" appends to the first page; a new result set (filter, sort, search) starts over.
    const [more, setMore] = useState<{ rows: Row[]; next: number | null }>({
        rows: [],
        next: products.nextPage,
    });
    const [seenProducts, setSeenProducts] = useState(products);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    if (products !== seenProducts) {
        setSeenProducts(products);
        setMore({ rows: [], next: products.nextPage });
        setLoading(false);
        setFailed(false);
    }
    const current = useRef(products);
    useEffect(() => {
        current.current = products;
    }, [products]);

    const burst = useRef<number[]>([]);

    const rows = [...products.data, ...more.rows];
    const hasFilters = filters.category !== null || filters.status !== null || filters.noprice || filters.nophoto;

    const visit = (next: Filters, nextSort: Sort, extra: Record<string, string> = {}) => {
        router.get(index.url({ query: toQuery(next, nextSort, extra) }), {}, { preserveState: true, replace: true });
    };

    const onKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
        if (e.key.length !== 1 || e.ctrlKey || e.metaKey || e.altKey) return;
        const now = performance.now();
        const last = burst.current[burst.current.length - 1];
        if (last !== undefined && now - last > BURST_BREAK_MS) burst.current = [];
        burst.current.push(now);
    };

    const isScan = (): boolean => {
        const t = burst.current;
        burst.current = [];
        if (t.length < BURST_MIN_CHARS) return false;
        return (t[t.length - 1] - t[0]) / (t.length - 1) <= BURST_MAX_AVG_GAP_MS;
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const term = q.trim();
        const scan = term !== '' && isScan();
        visit({ ...filters, q: term }, sort, scan ? { scan: '1' } : {});
    };

    const clearSearch = () => {
        setQ('');
        visit({ ...filters, q: '' }, sort);
    };

    const clearFilters = () =>
        visit({ ...filters, category: null, status: null, noprice: false, nophoto: false }, sort);

    const onSort = (key: string) => {
        const k = key as SortKey;
        const dir = sort.key === k ? (sort.dir === 'asc' ? 'desc' : 'asc') : 'asc';
        visit(filters, { key: k, dir });
    };

    const loadMore = async () => {
        if (more.next === null || loading) return;
        const origin = products;
        setLoading(true);
        setFailed(false);
        try {
            const { data } = await getJson<Page>(
                index.url({ query: toQuery(filters, sort, { page: String(more.next) }) }),
            );
            if (current.current !== origin) return;
            setMore((m) => ({ rows: [...m.rows, ...data.data], next: data.nextPage }));
        } catch {
            if (current.current === origin) setFailed(true);
        } finally {
            if (current.current === origin) setLoading(false);
        }
    };

    const addLink = (
        <Button asChild variant="outline" size="sm">
            <Link href={create.url()} data-action="PROD-ADD">
                <Plus aria-hidden />
                Tambah produk
            </Link>
        </Button>
    );

    return (
        <PageBody width="full">
            <Head title="Produk" />
            <PageHeader
                title="Produk"
                context={`${products.total} produk`}
                actions={
                    <>
                        {can('categories.manage') && (
                            <Button asChild variant="outline">
                                <Link href={categoriesIndex.url()} data-action="PROD-CATEGORIES">
                                    Kategori
                                </Link>
                            </Button>
                        )}
                        {can('products.import') && (
                            <Button asChild variant="outline">
                                <Link href={importCreate.url()} data-action="PROD-IMPORT">
                                    Impor
                                </Link>
                            </Button>
                        )}
                        {canManage && (
                            <Button asChild>
                                <Link href={create.url()} data-action="PROD-ADD">
                                    <Plus aria-hidden />
                                    Tambah produk
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />

            <form role="search" onSubmit={submit} data-action="PROD-SEARCH" className="mb-3">
                <div className="relative">
                    <Search
                        className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden
                    />
                    <Input
                        name="q"
                        data-action="PROD-SEARCH"
                        aria-label="Scan atau cari produk"
                        placeholder="Scan atau cari produk"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        onKeyDown={onKeyDown}
                        maxLength={64}
                        inputMode="search"
                        enterKeyHint="search"
                        autoComplete="off"
                        autoCapitalize="none"
                        spellCheck={false}
                        className="pl-9"
                    />
                </div>
            </form>

            <div className="mb-4 grid gap-3 sm:grid-cols-[minmax(0,14rem)_minmax(0,12rem)_auto_auto] sm:items-center">
                <select
                    aria-label="Kategori"
                    data-action="PROD-FILTER"
                    className={selectClass}
                    value={filters.category ?? ''}
                    onChange={(e) =>
                        visit({ ...filters, category: e.target.value ? Number(e.target.value) : null }, sort)
                    }
                >
                    <option value="">Semua kategori</option>
                    {categories.map((c) => (
                        <option key={c.id} value={c.id}>
                            {c.name}
                        </option>
                    ))}
                </select>
                <select
                    aria-label="Status"
                    data-action="PROD-FILTER"
                    className={selectClass}
                    value={filters.status ?? ''}
                    onChange={(e) => visit({ ...filters, status: (e.target.value || null) as Filters['status'] }, sort)}
                >
                    <option value="">Semua status</option>
                    <option value="active">Aktif</option>
                    <option value="inactive">Nonaktif</option>
                </select>
                <label data-compact-ok className="flex min-h-11 items-center gap-2 text-sm md:min-h-9">
                    <Checkbox
                        data-action="PROD-FILTER"
                        checked={filters.noprice}
                        onCheckedChange={(v) => visit({ ...filters, noprice: v === true }, sort)}
                        className="size-5"
                    />
                    Belum ada harga
                </label>
                <label data-compact-ok className="flex min-h-11 items-center gap-2 text-sm md:min-h-9">
                    <Checkbox
                        data-action="PROD-FILTER"
                        checked={filters.nophoto}
                        onCheckedChange={(v) => visit({ ...filters, nophoto: v === true }, sort)}
                        className="size-5"
                    />
                    Belum ada foto
                </label>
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
                            <Link href={create.url()} data-action="PROD-ADD">
                                <Plus aria-hidden />
                                Tambah produk
                            </Link>
                        </Button>
                    )}
                </div>
            )}

            {rows.length === 0 ? (
                scanMiss !== null ? null : filters.q !== '' ? (
                    <ListNoMatch
                        query={filters.q}
                        action="PROD-SEARCH"
                        onClear={clearSearch}
                        extra={canManage ? addLink : undefined}
                    />
                ) : hasFilters ? (
                    <ListNoMatch filtered action="PROD-FILTER" onClear={clearFilters} />
                ) : (
                    <ListEmpty
                        message="Belum ada produk."
                        action={
                            canManage ? (
                                <Button asChild>
                                    <Link href={create.url()} data-action="PROD-ADD">
                                        <Plus aria-hidden />
                                        Tambah produk
                                    </Link>
                                </Button>
                            ) : undefined
                        }
                    />
                )
            ) : (
                <>
                    <DataList
                        rows={rows}
                        from={products.from}
                        rowKey={(p) => p.id}
                        href={canManage ? (p) => edit.url({ product: p.id }) : undefined}
                        openAction="PROD-OPEN"
                        sort={sort}
                        onSort={onSort}
                        sortAction="PROD-SORT"
                        rowAction={canManage ? (p) => <ToggleButton row={p} /> : undefined}
                        caption="Daftar produk"
                        columns={[
                            {
                                key: 'name',
                                label: 'Produk',
                                sort: 'name',
                                cell: (p) => (
                                    <span className="flex items-center gap-3">
                                        <ProductThumb key={p.thumb ?? 'none'} src={p.thumb} size={32} />
                                        <span className="block min-w-0">
                                            {p.name}
                                            <span className="block text-xs font-normal text-muted-foreground">
                                                {p.code}
                                            </span>
                                        </span>
                                    </span>
                                ),
                            },
                            { key: 'category', label: 'Kategori', cell: (p) => p.category ?? '—' },
                            {
                                key: 'price',
                                label: 'Harga jual',
                                sort: 'price',
                                align: 'right',
                                cell: (p) => <PriceCell price={p.price} />,
                            },
                            {
                                key: 'stock',
                                label: 'Stok',
                                sort: 'stock',
                                align: 'right',
                                cell: (p) => <StockCell p={p} />,
                            },
                            { key: 'status', label: 'Status', cell: (p) => <StatusBadge active={p.isActive} /> },
                        ]}
                        phoneRow={(p) => ({
                            leading: <ProductThumb key={p.thumb ?? 'none'} src={p.thumb} size={40} />,
                            title: p.name,
                            figure: <PriceCell price={p.price} />,
                            secondary: phoneSecondary(p),
                        })}
                    />

                    <div className="flex flex-col items-center gap-2 px-4 py-6">
                        <p className="tabular text-sm text-muted-foreground">
                            Menampilkan {rows.length} dari {products.total} produk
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
                                data-action="PROD-MORE"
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

/**
 * PROD-TOGGLE (BR-21): deactivate or activate from the list; the server answers with a toast and Urungkan, and the
 * list reloads (an inactive product leaves the Aktif filter). A product holding stock is refused with the reason.
 */
function ToggleButton({ row }: { row: Row }) {
    const online = useOnline();
    const [busy, setBusy] = useState(false);
    const label = row.isActive ? 'Nonaktifkan' : 'Aktifkan';
    return (
        <Button
            type="button"
            variant="ghost"
            size="sm"
            data-action="PROD-TOGGLE"
            aria-label={`${label} ${row.name}`}
            disabled={busy || !online}
            className={cn('min-h-11 md:min-h-0', row.isActive ? 'text-destructive' : 'text-primary')}
            onClick={() =>
                router.post(
                    toggle.url({ product: row.id }),
                    {},
                    {
                        preserveScroll: true,
                        preserveState: true,
                        onStart: () => setBusy(true),
                        onError: (errors) => {
                            const e = errors as Record<string, string | undefined>;
                            toast.error(e.product ?? e.form ?? 'Gagal menyimpan.', { duration: Infinity });
                        },
                        onFinish: () => setBusy(false),
                    },
                )
            }
        >
            {busy && <Spinner />}
            {label}
        </Button>
    );
}

ProductsIndex.layout = { title: 'Produk' };
