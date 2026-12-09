import { Head, Link, router, usePage } from '@inertiajs/react';
import { PackagePlus } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { DataList } from '@/components/app/data-list';
import { Field } from '@/components/app/field';
import { ListEmpty } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateCompact } from '@/lib/format';
import { getJson } from '@/lib/http';
import { reasonLabel } from '@/lib/issuing';
import { useCan } from '@/lib/permissions';
import { index, show } from '@/routes/stock/documents';
import { create as receiveCreate } from '@/routes/stock/receive';

type DocType = 'TB' | 'BK' | 'SO';
type Doc = {
    id: number;
    type: DocType;
    number: string;
    status: string;
    date: string;
    supplier: string | null;
    reason: string | null;
    lines: number;
    user: string;
};
type Page = { from: number; total: number; data: Doc[]; nextPage: number | null };
type Filters = { type: DocType | null; from: string | null; to: string | null };

type Props = { documents: Page; filters: Filters };

const TYPE_LABEL: Record<DocType, string> = { TB: 'Penerimaan', BK: 'Pengeluaran', SO: 'Hitung stok' };

const TYPE_OPTIONS: DocType[] = ['TB', 'BK', 'SO'];

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-base text-foreground outline-none transition-[border-color] duration-[var(--dur-fast)] focus-visible:border-ring pointer-coarse:h-11 md:text-sm';

/** The reason of an issue (BR-18) in words; the code itself is never shown. */
function partyOf(d: Doc): string | null {
    return reasonLabel(d.reason) ?? d.reason;
}

function toQuery(filters: Filters, extra: Record<string, string> = {}): Record<string, string> {
    const query: Record<string, string> = {};
    if (filters.type) query.type = filters.type;
    if (filters.from) query.from = filters.from;
    if (filters.to) query.to = filters.to;
    return { ...query, ...extra };
}

function Status({ status, type }: { status: string; type: DocType }) {
    if (status === 'POSTED') return <>{type === 'SO' ? 'Diposting' : 'Tersimpan'}</>;
    return <Badge className="border-transparent bg-muted text-muted-foreground">Dibatalkan</Badge>;
}

/** SCR-DOCS, Riwayat dokumen stok: TB, BK and SO documents of the active outlet, newest first, with type and date filters. */
export default function StockDocuments({ documents, filters }: Props) {
    const can = useCan();
    const errors = usePage().props.errors as Record<string, string> | undefined;

    const [from, setFrom] = useState(filters.from ?? '');
    const [to, setTo] = useState(filters.to ?? '');
    const [seenFilters, setSeenFilters] = useState(filters);
    if (filters !== seenFilters) {
        setSeenFilters(filters);
        setFrom(filters.from ?? '');
        setTo(filters.to ?? '');
    }

    const [more, setMore] = useState<{ rows: Doc[]; next: number | null }>({ rows: [], next: documents.nextPage });
    const [seen, setSeen] = useState(documents);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    if (documents !== seen) {
        setSeen(documents);
        setMore({ rows: [], next: documents.nextPage });
        setLoading(false);
        setFailed(false);
    }
    const current = useRef(documents);
    useEffect(() => {
        current.current = documents;
    }, [documents]);

    const rows = [...documents.data, ...more.rows];
    const filtered = filters.type !== null || filters.from !== null || filters.to !== null;

    const visit = (next: Filters) => {
        router.get(index.url({ query: toQuery(next) }), {}, { preserveState: true, replace: true });
    };

    const loadMore = async () => {
        if (more.next === null || loading) return;
        const origin = documents;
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
            <Head title="Riwayat dokumen stok" />
            <PageHeader
                title="Riwayat dokumen"
                context={`${documents.total} dokumen`}
                actions={
                    can('stock.receive') && (
                        <Button asChild>
                            <Link href={receiveCreate.url()} data-action="STOCK-RECEIVE">
                                <PackagePlus aria-hidden />
                                Terima barang
                            </Link>
                        </Button>
                    )
                }
            />

            <div className="mb-4 grid gap-3 sm:grid-cols-[minmax(0,12rem)_minmax(0,11rem)_minmax(0,11rem)_auto] sm:items-start">
                <Field label="Jenis">
                    <select
                        data-action="DOCS-FILTER"
                        className={selectClass}
                        value={filters.type ?? ''}
                        onChange={(e) => visit({ ...filters, type: (e.target.value || null) as DocType | null })}
                    >
                        <option value="">Semua jenis</option>
                        {TYPE_OPTIONS.map((t) => (
                            <option key={t} value={t}>
                                {TYPE_LABEL[t]}
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label="Dari tanggal" error={errors?.from}>
                    <Input
                        type="date"
                        data-action="DOCS-FILTER"
                        value={from}
                        onChange={(e) => {
                            setFrom(e.target.value);
                            visit({ ...filters, from: e.target.value || null });
                        }}
                    />
                </Field>
                <Field label="Sampai tanggal" error={errors?.to}>
                    <Input
                        type="date"
                        data-action="DOCS-FILTER"
                        value={to}
                        onChange={(e) => {
                            setTo(e.target.value);
                            visit({ ...filters, to: e.target.value || null });
                        }}
                    />
                </Field>
                {filtered && (
                    <Button
                        type="button"
                        variant="outline"
                        data-action="DOCS-FILTER"
                        className="sm:mt-[1.625rem]"
                        onClick={() => visit({ type: null, from: null, to: null })}
                    >
                        Hapus filter
                    </Button>
                )}
            </div>

            {rows.length === 0 ? (
                <ListEmpty message="Belum ada dokumen pada periode ini." />
            ) : (
                <>
                    <DataList
                        rows={rows}
                        from={documents.from}
                        rowKey={(d) => d.id}
                        href={(d) => show.url({ number: d.number })}
                        openAction="DOCS-OPEN"
                        caption="Daftar dokumen stok"
                        columns={[
                            {
                                key: 'number',
                                label: 'Nomor',
                                cell: (d) => <span className="tabular whitespace-nowrap">{d.number}</span>,
                            },
                            { key: 'type', label: 'Jenis', cell: (d) => TYPE_LABEL[d.type] },
                            {
                                key: 'date',
                                label: 'Tanggal',
                                className: 'whitespace-nowrap',
                                cell: (d) => formatDateCompact(d.date),
                            },
                            { key: 'party', label: 'Pemasok / alasan', cell: (d) => d.supplier ?? partyOf(d) ?? '—' },
                            {
                                key: 'lines',
                                label: 'Baris',
                                align: 'right',
                                className: 'hidden lg:table-cell',
                                cell: (d) => d.lines,
                            },
                            { key: 'user', label: 'Pengguna', className: 'hidden lg:table-cell', cell: (d) => d.user },
                            { key: 'status', label: 'Status', cell: (d) => <Status status={d.status} type={d.type} /> },
                        ]}
                        phoneRow={(d) => ({
                            title: <span className="tabular">{d.number}</span>,
                            figure: `${d.lines} baris`,
                            secondary: (
                                <>
                                    {TYPE_LABEL[d.type]} · {formatDateCompact(d.date)}
                                    {(d.supplier ?? partyOf(d)) && ` · ${d.supplier ?? partyOf(d)}`}
                                    {d.status !== 'POSTED' && ' · Dibatalkan'}
                                </>
                            ),
                        })}
                    />

                    <div className="flex flex-col items-center gap-2 px-4 py-6">
                        <p className="tabular text-sm text-muted-foreground">
                            Menampilkan {rows.length} dari {documents.total} dokumen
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
                                data-action="DOCS-MORE"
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

StockDocuments.layout = { title: 'Riwayat dokumen' };
