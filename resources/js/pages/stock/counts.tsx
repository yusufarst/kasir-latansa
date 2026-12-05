import { Head, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

import { DataList } from '@/components/app/data-list';
import { Field } from '@/components/app/field';
import { ListEmpty } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { selectClass } from '@/components/stock/banner';
import { type CountStatus, CountStatusBadge } from '@/components/stock/count-status';
import { useStockCommit } from '@/components/stock/use-stock-commit';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import { formatDateCompact } from '@/lib/format';
import { getJson, type HttpError } from '@/lib/http';
import { index, show, store } from '@/routes/stock/counts';

type Count = {
    id: number;
    number: string;
    status: CountStatus;
    date: string;
    createdAt: string;
    postedAt: string | null;
    user: string;
    category: string | null;
    lines: number;
};
type Page = { from: number; total: number; data: Count[]; nextPage: number | null };
type Filters = { status: CountStatus | null };

type Props = {
    counts: Page;
    filters: Filters;
    categories: { id: number; name: string }[];
};

type StartReply = { document_id: number; number: string; replayed: boolean };

const CHIPS: { key: CountStatus | null; label: string }[] = [
    { key: null, label: 'Semua' },
    { key: 'DRAFT', label: 'Draf' },
    { key: 'POSTED', label: 'Diposting' },
    { key: 'CANCELLED', label: 'Dibatalkan' },
];

function toQuery(filters: Filters, extra: Record<string, string> = {}): Record<string, string> {
    return { ...(filters.status ? { status: filters.status } : {}), ...extra };
}

/** SCR-COUNTS, Hitung stok: drafts first, then history, with Mulai hitung (C-06, optionally for one category). */
export default function StockCounts({ counts, filters, categories }: Props) {
    const online = useOnline();
    const [scope, setScope] = useState('');
    const [error, setError] = useState<string | null>(null);
    const start = useStockCommit<{ scope_category_id: number | null }, StartReply>(() => store.url());

    // "Muat lebih banyak" appends to the first page; a new result set (filter) starts over.
    const [more, setMore] = useState<{ rows: Count[]; next: number | null }>({ rows: [], next: counts.nextPage });
    const [seen, setSeen] = useState(counts);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    if (counts !== seen) {
        setSeen(counts);
        setMore({ rows: [], next: counts.nextPage });
        setLoading(false);
        setFailed(false);
    }
    const current = useRef(counts);
    useEffect(() => {
        current.current = counts;
    }, [counts]);

    const rows = [...counts.data, ...more.rows];

    const visit = (next: Filters) => {
        router.get(index.url({ query: toQuery(next) }), {}, { preserveState: true, replace: true });
    };

    const loadMore = async () => {
        if (more.next === null || loading) return;
        const origin = counts;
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

    const begin = async () => {
        if (start.busy || !online) return;
        setError(null);
        const out = await start.submit({ scope_category_id: scope === '' ? null : Number(scope) });
        switch (out.kind) {
            case 'success':
                router.visit(show.url({ count: out.result.document_id }));
                return;
            case 'rejected':
                setError(out.error.status === 422 ? 'Kategori tidak ditemukan.' : (out.error as HttpError).message);
                return;
            case 'not-recorded':
                setError('Belum tercatat. Coba lagi.');
                return;
            case 'unknown':
                setError('Koneksi terputus. Belum diketahui apakah hitungan sudah dibuat. Pilih Mulai hitung lagi.');
                return;
            default:
                return;
        }
    };

    const filtered = filters.status !== null;

    return (
        <PageBody width="full">
            <Head title="Hitung stok" />
            <PageHeader title="Hitung stok" context={`${counts.total} hitungan`} />

            <section aria-label="Mulai hitung baru" className="mb-4 rounded-[10px] border p-3 md:p-4">
                <div className="grid gap-3 sm:grid-cols-[minmax(0,16rem)_auto] sm:items-end">
                    <Field label="Kategori (opsional)">
                        <select
                            name="scope_category_id"
                            data-action="COUNTS-START"
                            className={selectClass}
                            value={scope}
                            disabled={start.busy}
                            onChange={(e) => setScope(e.target.value)}
                        >
                            <option value="">Semua kategori</option>
                            {categories.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                </option>
                            ))}
                        </select>
                    </Field>
                    <Button
                        type="button"
                        size="lg"
                        data-action="COUNTS-START"
                        disabled={start.busy || !online}
                        onClick={() => void begin()}
                    >
                        {start.busy && <Spinner />}
                        {start.busy ? 'Membuat…' : 'Mulai hitung'}
                    </Button>
                </div>
                {!online && <p className="text-caption mt-2 text-muted-foreground">Menunggu koneksi</p>}
                {error && (
                    <p role="alert" className="mt-2 text-sm text-destructive">
                        {error}
                    </p>
                )}
            </section>

            <div role="group" aria-label="Status hitungan" className="mb-4 flex flex-wrap gap-2">
                {CHIPS.map((chip) => {
                    const active = filters.status === chip.key;
                    return (
                        <Button
                            key={chip.label}
                            type="button"
                            size="sm"
                            variant={active ? 'default' : 'outline'}
                            aria-pressed={active}
                            data-action="COUNTS-FILTER"
                            onClick={() => visit({ status: chip.key })}
                        >
                            {chip.label}
                        </Button>
                    );
                })}
            </div>

            {rows.length === 0 ? (
                <ListEmpty
                    message={filtered ? 'Tidak ada hitungan dengan status ini.' : 'Belum ada hitung stok.'}
                    action={
                        filtered ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-action="COUNTS-FILTER"
                                onClick={() => visit({ status: null })}
                            >
                                Hapus filter
                            </Button>
                        ) : undefined
                    }
                />
            ) : (
                <>
                    <DataList
                        rows={rows}
                        from={counts.from}
                        rowKey={(c) => c.id}
                        href={(c) => show.url({ count: c.id })}
                        openAction="COUNTS-OPEN"
                        caption="Daftar hitung stok"
                        columns={[
                            {
                                key: 'number',
                                label: 'Nomor',
                                cell: (c) => <span className="tabular">{c.number}</span>,
                            },
                            { key: 'date', label: 'Tanggal', cell: (c) => formatDateCompact(c.date) },
                            { key: 'category', label: 'Kategori', cell: (c) => c.category ?? 'Semua kategori' },
                            { key: 'lines', label: 'Dihitung', align: 'right', cell: (c) => `${c.lines} produk` },
                            { key: 'user', label: 'Pengguna', cell: (c) => c.user },
                            { key: 'status', label: 'Status', cell: (c) => <CountStatusBadge status={c.status} /> },
                        ]}
                        phoneRow={(c) => ({
                            title: <span className="tabular">{c.number}</span>,
                            figure: <CountStatusBadge status={c.status} />,
                            secondary: (
                                <>
                                    {formatDateCompact(c.date)} · {c.category ?? 'Semua kategori'} · {c.lines} produk
                                </>
                            ),
                        })}
                    />

                    <div className="flex flex-col items-center gap-2 px-4 py-6">
                        <p className="tabular text-sm text-muted-foreground">
                            Menampilkan {rows.length} dari {counts.total} hitungan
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
                                data-action="COUNTS-MORE"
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

StockCounts.layout = { title: 'Hitung stok' };
