import { Head, Link, router } from '@inertiajs/react';
import { ChevronRight, ClipboardCheck, PackageMinus, PackagePlus, Pencil } from 'lucide-react';
import { type ReactNode, useEffect, useRef, useState } from 'react';

import { ListEmpty } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
import { useStockCommit } from '@/components/stock/use-stock-commit';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { formatDateTimeCompact, formatQty, formatQtyUnit } from '@/lib/format';
import { getJson, type HttpError } from '@/lib/http';
import { useCan } from '@/lib/permissions';
import { cn } from '@/lib/utils';
import { edit as productEdit } from '@/routes/products';
import { show as saleShow } from '@/routes/sales';
import { show as countShow, store as countStore } from '@/routes/stock/counts';
import { show as documentShow } from '@/routes/stock/documents';
import { create as issueCreate } from '@/routes/stock/issue';
import { show } from '@/routes/stock/items';
import { create as receiveCreate } from '@/routes/stock/receive';

type State = 'ok' | 'low' | 'negative' | 'empty';
type Movement = {
    id: number;
    type: string;
    qtyMilli: number;
    afterMilli: number;
    number: string | null;
    document: boolean;
    sale: boolean;
    at: string;
    user: string;
};
type Ledger = { from: number; total: number; data: Movement[]; nextPage: number | null };

type Props = {
    product: {
        id: number;
        code: string;
        name: string;
        photo: string | null;
        unit: string;
        trackStock: boolean;
        active: boolean;
        qtyMilli: number;
        minMilli: number;
        state: State;
    };
    ledger: Ledger;
    can: { edit: boolean };
    outletName: string | null;
};

const TYPE_LABEL: Record<string, string> = {
    SALE: 'Penjualan',
    SALE_VOID: 'Transaksi dibatalkan',
    RETURN: 'Retur',
    RECEIVE: 'Penerimaan',
    ISSUE: 'Pengeluaran',
    COUNT: 'Hitung stok',
    // KASIR-DEF-005 option A: a value-only correction after stock sold below zero was received or counted again.
    REVALUE: 'Koreksi nilai stok',
};

const STATE_WORD: Record<State, string | null> = { ok: null, low: 'Menipis', negative: 'Minus', empty: 'Habis' };

/** "+24 pcs" / "-3 pcs": the sign is always shown for a movement. */
function signed(milli: number, unit: string): string {
    if (milli === 0) {
        return '—';
    }

    return `${milli > 0 ? '+' : ''}${formatQtyUnit(milli, unit)}`;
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

/** The document number of a ledger row: a link for stock documents and, with pos.sell or sales.view_all, for sales (ITEM-DOC). */
function DocCell({ row }: { row: Movement }): ReactNode {
    const can = useCan();
    if (!row.number) return '—';
    const sale = row.sale && can('pos.sell|sales.view_all');
    if (!row.document && !sale) return row.number;
    return (
        <Link
            href={sale ? saleShow.url({ number: row.number }) : documentShow.url({ number: row.number })}
            data-action="ITEM-DOC"
            className="font-medium underline-offset-4 hover:underline"
        >
            {row.number}
        </Link>
    );
}

/** SCR-STOCK-ITEM, Kartu stok: the balance of one product in the active outlet and its ledger, newest first. */
/** ITEM-COUNT: starts a count draft (C-06) and opens its sheet with this product waiting for its quantity. */
function CountButton({ productId }: { productId: number }) {
    const online = useOnline();
    const [error, setError] = useState<string | null>(null);
    const start = useStockCommit<{ scope_category_id: number | null }, { document_id: number; number: string }>(() =>
        countStore.url(),
    );

    const begin = async () => {
        if (start.busy || !online) return;
        setError(null);
        const out = await start.submit({ scope_category_id: null });
        if (out.kind === 'success') {
            router.visit(countShow.url({ count: out.result.document_id }, { query: { product: String(productId) } }));
        } else if (out.kind === 'rejected') {
            setError((out.error as HttpError).message);
        } else if (out.kind === 'not-recorded') {
            setError('Belum tercatat. Coba lagi.');
        } else if (out.kind === 'unknown') {
            setError('Koneksi terputus. Belum diketahui apakah hitungan sudah dibuat. Coba lagi.');
        }
    };

    return (
        <>
            <Button
                type="button"
                variant="outline"
                data-action="ITEM-COUNT"
                disabled={start.busy || !online}
                onClick={() => void begin()}
            >
                {start.busy ? <Spinner /> : <ClipboardCheck aria-hidden />}
                Hitung produk ini
            </Button>
            {error && (
                <p role="alert" className="basis-full text-sm text-destructive">
                    {error}
                </p>
            )}
        </>
    );
}

export default function StockItem({ product, ledger, can: allowed, outletName }: Props) {
    const can = useCan();

    const [more, setMore] = useState<{ rows: Movement[]; next: number | null }>({ rows: [], next: ledger.nextPage });
    const [seen, setSeen] = useState(ledger);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    if (ledger !== seen) {
        setSeen(ledger);
        setMore({ rows: [], next: ledger.nextPage });
        setLoading(false);
        setFailed(false);
    }
    const current = useRef(ledger);
    useEffect(() => {
        current.current = ledger;
    }, [ledger]);

    const rows = [...ledger.data, ...more.rows];

    const loadMore = async () => {
        if (more.next === null || loading) return;
        const origin = ledger;
        setLoading(true);
        setFailed(false);
        try {
            const { data } = await getJson<Ledger>(
                show.url({ product: product.id }, { query: { page: String(more.next) } }),
            );
            if (current.current !== origin) return;
            setMore((m) => ({ rows: [...m.rows, ...data.data], next: data.nextPage }));
        } catch {
            if (current.current === origin) setFailed(true);
        } finally {
            if (current.current === origin) setLoading(false);
        }
    };

    return (
        <PageBody width="reading">
            <Head title={`Kartu stok ${product.name}`} />
            <PageHeader
                title={product.name}
                context={[product.code, outletName].filter(Boolean).join(' · ')}
                actions={
                    <>
                        {allowed.edit && (
                            <Button asChild variant="outline">
                                <Link href={productEdit.url({ product: product.id })} data-action="ITEM-EDIT">
                                    <Pencil aria-hidden />
                                    Ubah produk
                                </Link>
                            </Button>
                        )}
                        {can('stock.count') && product.trackStock && product.active && (
                            <CountButton productId={product.id} />
                        )}
                        {can('stock.issue') && product.trackStock && product.active && (
                            <Button asChild variant="outline">
                                <Link
                                    href={issueCreate.url({ query: { product: String(product.id) } })}
                                    data-action="ITEM-ISSUE"
                                >
                                    <PackageMinus aria-hidden />
                                    Keluarkan
                                </Link>
                            </Button>
                        )}
                        {can('stock.receive') && product.trackStock && product.active && (
                            <Button asChild>
                                <Link
                                    href={receiveCreate.url({ query: { product: String(product.id) } })}
                                    data-action="ITEM-RECEIVE"
                                >
                                    <PackagePlus aria-hidden />
                                    Terima
                                </Link>
                            </Button>
                        )}
                    </>
                }
            />

            <section aria-label="Saldo stok" className="mb-6 flex items-center gap-4 rounded-[10px] border p-4">
                <ProductThumb key={product.photo ?? 'none'} src={product.photo} size={96} />
                <div className="min-w-0">
                    <p className="text-sm text-muted-foreground">Stok sekarang</p>
                    <p className="text-figure-xl tabular" data-testid="item-balance">
                        {formatQtyUnit(product.qtyMilli, product.unit)}
                    </p>
                    <p className="mt-1 flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <StateBadge state={product.state} />
                        {product.minMilli > 0 && <span>Minimum {formatQtyUnit(product.minMilli, product.unit)}</span>}
                        {!product.active && <span>Nonaktif</span>}
                    </p>
                </div>
            </section>

            <h2 className="text-title-section mb-2">Riwayat stok</h2>

            {rows.length === 0 ? (
                <ListEmpty message="Belum ada pergerakan stok untuk produk ini." />
            ) : (
                <>
                    <div className="hidden md:block">
                        <table className="w-full border-collapse text-sm">
                            <caption className="sr-only">Riwayat pergerakan stok</caption>
                            <thead className="bg-muted">
                                <tr>
                                    <th
                                        scope="col"
                                        className="h-10 w-12 px-2 text-right text-xs font-medium text-muted-foreground lg:px-3"
                                    >
                                        No.
                                    </th>
                                    <th
                                        scope="col"
                                        className="h-10 px-2 text-left text-xs font-medium text-muted-foreground lg:px-3"
                                    >
                                        Waktu
                                    </th>
                                    <th
                                        scope="col"
                                        className="h-10 px-2 text-left text-xs font-medium text-muted-foreground lg:px-3"
                                    >
                                        Jenis
                                    </th>
                                    <th
                                        scope="col"
                                        className="h-10 px-2 text-right text-xs font-medium text-muted-foreground lg:px-3"
                                    >
                                        Jumlah
                                    </th>
                                    <th
                                        scope="col"
                                        className="h-10 px-2 text-right text-xs font-medium text-muted-foreground lg:px-3"
                                    >
                                        Saldo
                                    </th>
                                    <th
                                        scope="col"
                                        className="h-10 px-2 text-left text-xs font-medium text-muted-foreground lg:px-3"
                                    >
                                        Dokumen
                                    </th>
                                    <th
                                        scope="col"
                                        className="h-10 px-2 text-left text-xs font-medium text-muted-foreground lg:px-3"
                                    >
                                        Pengguna
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r, i) => (
                                    <tr key={r.id} className="border-b last:border-b-0" data-testid="ledger-row">
                                        <td className="tabular h-10 px-2 text-right text-muted-foreground lg:px-3">
                                            {ledger.from + i}
                                        </td>
                                        <td className="px-2 py-2 whitespace-nowrap lg:px-3">
                                            {formatDateTimeCompact(r.at)}
                                        </td>
                                        <td className="px-2 py-2 lg:px-3">{TYPE_LABEL[r.type] ?? r.type}</td>
                                        <td
                                            className={cn(
                                                'tabular px-2 py-2 text-right lg:px-3',
                                                r.qtyMilli < 0 && 'text-destructive',
                                            )}
                                        >
                                            {signed(r.qtyMilli, product.unit)}
                                        </td>
                                        <td className="tabular px-2 py-2 text-right lg:px-3">
                                            {formatQtyUnit(r.afterMilli, product.unit)}
                                        </td>
                                        <td className="px-2 py-2 lg:px-3">
                                            <DocCell row={r} />
                                        </td>
                                        <td className="px-2 py-2 lg:px-3">{r.user}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>

                    <ul className="divide-y md:hidden" aria-label="Riwayat pergerakan stok">
                        {rows.map((r, i) => {
                            const body = (
                                <>
                                    <span className="tabular w-7 shrink-0 pt-0.5 text-right text-sm text-muted-foreground">
                                        {ledger.from + i}.
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="flex items-baseline justify-between gap-2">
                                            <span className="min-w-0 truncate font-medium">
                                                {TYPE_LABEL[r.type] ?? r.type}
                                            </span>
                                            <span
                                                className={cn('tabular shrink-0', r.qtyMilli < 0 && 'text-destructive')}
                                            >
                                                {signed(r.qtyMilli, product.unit)}
                                            </span>
                                        </span>
                                        <span className="mt-0.5 block truncate text-sm text-muted-foreground">
                                            {r.number ? `${r.number} · ` : ''}
                                            {formatDateTimeCompact(r.at)} · saldo {formatQty(r.afterMilli)}
                                        </span>
                                    </span>
                                </>
                            );
                            return (
                                <li key={r.id} data-testid="ledger-row">
                                    {r.number && r.document ? (
                                        <Link
                                            href={documentShow.url({ number: r.number })}
                                            data-action="ITEM-DOC"
                                            className="flex min-h-14 items-start gap-3 px-4 py-2.5"
                                        >
                                            {body}
                                            <ChevronRight
                                                className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                                                aria-hidden
                                            />
                                        </Link>
                                    ) : (
                                        <div className="flex min-h-14 items-start gap-3 px-4 py-2.5">{body}</div>
                                    )}
                                </li>
                            );
                        })}
                    </ul>

                    <div className="flex flex-col items-center gap-2 px-4 py-6">
                        <p className="tabular text-sm text-muted-foreground">
                            Menampilkan {rows.length} dari {ledger.total} pergerakan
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
                                data-action="ITEM-MORE"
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

StockItem.layout = { title: 'Kartu stok' };
