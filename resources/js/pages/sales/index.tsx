import { Head, router, usePage } from '@inertiajs/react';
import { ScanBarcode, TriangleAlert } from 'lucide-react';
import { type FormEvent, useEffect, useMemo, useRef, useState } from 'react';

import { DataList } from '@/components/app/data-list';
import { ListEmpty } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { SalesTabs } from '@/components/app/sales-tabs';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { type ScanEvent, useScanner } from '@/hooks/use-scanner';
import { loadDevice } from '@/lib/device';
import { formatDateCompact, formatDateTimeCompact, formatMoney, formatTime, todayWib } from '@/lib/format';
import { getJson } from '@/lib/http';
import { SALE_STATUS_LABEL, type SaleStatus } from '@/lib/sales';
import { normalizeCode } from '@/lib/scanner';
import { isDialogOpen } from '@/lib/shell';
import { cn } from '@/lib/utils';
import { index, show } from '@/routes/sales';

type Row = {
    id: number;
    number: string;
    status: SaleStatus;
    total: number;
    at: string;
    cashier: string;
    lines: number;
    returned: boolean;
};

type Page = { from: number; total: number; data: Row[]; nextPage: number | null };
type Filters = { from: string; to: string; status: SaleStatus | null; user: number | null };

type Props = {
    sales: Page;
    filters: Filters;
    scanMiss: string | null;
    cashiers: { id: number; name: string }[];
    can: { viewAll: boolean; shifts: boolean };
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-base text-foreground outline-none transition-[border-color] duration-[var(--dur-fast)] focus-visible:border-ring pointer-coarse:h-11 md:text-sm';

function toQuery(filters: Filters, extra: Record<string, string> = {}): Record<string, string> {
    const query: Record<string, string> = { from: filters.from, to: filters.to };
    if (filters.status) query.status = filters.status;
    if (filters.user !== null) query.user = String(filters.user);
    return { ...query, ...extra };
}

function StatusBadge({ status }: { status: SaleStatus }) {
    return (
        <Badge
            className={cn(
                'border-transparent',
                status === 'COMPLETED' ? 'bg-success-tint text-success' : 'bg-muted text-muted-foreground',
            )}
        >
            {SALE_STATUS_LABEL[status]}
        </Badge>
    );
}

/** SCR-SALES, Transaksi (W-15): find a receipt by scan or number, then the numbered list of sales; Kasir sees own sales (R-VIEW). */
export default function SalesIndex({ sales, filters, scanMiss, cashiers, can }: Props) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const device = useMemo(() => loadDevice(), []);
    const scanRef = useRef<HTMLInputElement>(null);
    const today = todayWib();

    const [q, setQ] = useState(scanMiss ?? '');
    const [seenMiss, setSeenMiss] = useState(scanMiss);
    if (scanMiss !== seenMiss) {
        setSeenMiss(scanMiss);
        setQ(scanMiss ?? '');
    }

    // "Muat lebih banyak" appends to the first page; a new result set starts over.
    const [more, setMore] = useState<{ rows: Row[]; next: number | null }>({ rows: [], next: sales.nextPage });
    const [seen, setSeen] = useState(sales);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    if (sales !== seen) {
        setSeen(sales);
        setMore({ rows: [], next: sales.nextPage });
        setLoading(false);
        setFailed(false);
    }
    const current = useRef(sales);
    useEffect(() => {
        current.current = sales;
    }, [sales]);

    useEffect(() => {
        const touch = window.matchMedia('(pointer: coarse)').matches;
        if (device.scannerAttached || !touch) scanRef.current?.select();
    }, [device.scannerAttached, scanMiss]);

    const rows = [...sales.data, ...more.rows];
    const filtered = filters.from !== today || filters.to !== today || filters.status !== null || filters.user !== null;

    const visit = (next: Filters, extra: Record<string, string> = {}) => {
        router.get(index.url({ query: toQuery(next, extra) }), {}, { preserveState: true, replace: true });
    };
    const reset = () => router.get(index.url(), {}, { preserveState: true, replace: true });

    // SALES-LOOKUP: a scanned or typed number goes to the server, which opens the sale or answers scanMiss (IS-07).
    const lookup = (code: string) => visit(filters, { q: code });
    useScanner({
        gapMs: device.burstGapMs,
        onIgnored: () => undefined,
        onScan: (event: ScanEvent) => {
            const norm = normalizeCode(event.raw);
            if (!norm.ok || isDialogOpen()) return;
            setQ(norm.code);
            lookup(norm.code);
        },
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const typed = q.trim();
        if (typed !== '') lookup(typed);
    };

    const loadMore = async () => {
        if (more.next === null || loading) return;
        const origin = sales;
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

    const period =
        filters.from === filters.to
            ? filters.from === today
                ? 'hari ini'
                : formatDateCompact(filters.from)
            : 'periode ini';

    return (
        <PageBody width="full">
            <Head title="Transaksi" />
            <PageHeader
                title="Transaksi"
                context={`${sales.total} transaksi ${period}${can.viewAll ? '' : ' (milik Anda)'}`}
            />
            <SalesTabs current="sales" />

            <form role="search" onSubmit={submit} className="mb-3">
                <label htmlFor="sales-lookup" className="sr-only">
                    Scan struk atau ketik nomor
                </label>
                <div className="relative">
                    <ScanBarcode
                        className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden
                    />
                    <Input
                        id="sales-lookup"
                        ref={scanRef}
                        name="q"
                        data-scan-field
                        data-action="SALES-LOOKUP"
                        placeholder="Scan struk atau ketik nomor"
                        value={q}
                        onChange={(e) => setQ(e.target.value)}
                        maxLength={64}
                        inputMode={device.scannerAttached ? 'none' : 'search'}
                        enterKeyHint="search"
                        autoComplete="off"
                        autoCapitalize="characters"
                        spellCheck={false}
                        className="pl-9"
                    />
                </div>
            </form>

            {scanMiss !== null && (
                <div
                    role="status"
                    className="mb-4 flex items-center gap-2 rounded-[10px] border bg-warning-tint p-3 text-sm text-warning"
                >
                    <TriangleAlert className="size-4 shrink-0" aria-hidden />
                    <span className="min-w-0">
                        Struk tidak ditemukan. <span className="break-all">({scanMiss})</span>
                    </span>
                </div>
            )}

            <div
                role="group"
                aria-label="Filter transaksi"
                className={cn(
                    'mb-4 grid gap-3 sm:grid-cols-2',
                    can.viewAll ? 'lg:grid-cols-4' : 'lg:grid-cols-3',
                    'lg:max-w-4xl',
                )}
            >
                <div className="grid gap-1.5">
                    <label htmlFor="sales-from" className="text-sm font-medium">
                        Dari tanggal
                    </label>
                    <Input
                        id="sales-from"
                        type="date"
                        data-action="SALES-FILTER"
                        value={filters.from}
                        onChange={(e) => {
                            const from = e.target.value;
                            if (from) visit({ ...filters, from, to: filters.to < from ? from : filters.to });
                        }}
                    />
                </div>
                <div className="grid gap-1.5">
                    <label htmlFor="sales-to" className="text-sm font-medium">
                        Sampai tanggal
                    </label>
                    <Input
                        id="sales-to"
                        type="date"
                        data-action="SALES-FILTER"
                        aria-invalid={errors.to ? true : undefined}
                        aria-describedby={errors.to ? 'sales-to-err' : undefined}
                        value={filters.to}
                        onChange={(e) => {
                            const to = e.target.value;
                            if (to) visit({ ...filters, from: filters.from > to ? to : filters.from, to });
                        }}
                    />
                    {errors.to && (
                        <p id="sales-to-err" role="alert" className="text-sm text-destructive">
                            {errors.to}
                        </p>
                    )}
                </div>
                <div className="grid gap-1.5">
                    <label htmlFor="sales-status" className="text-sm font-medium">
                        Status
                    </label>
                    <select
                        id="sales-status"
                        data-action="SALES-FILTER"
                        className={selectClass}
                        value={filters.status ?? ''}
                        onChange={(e) => visit({ ...filters, status: (e.target.value || null) as SaleStatus | null })}
                    >
                        <option value="">Semua status</option>
                        <option value="COMPLETED">{SALE_STATUS_LABEL.COMPLETED}</option>
                        <option value="VOIDED">{SALE_STATUS_LABEL.VOIDED}</option>
                    </select>
                </div>
                {can.viewAll && (
                    <div className="grid gap-1.5">
                        <label htmlFor="sales-user" className="text-sm font-medium">
                            Kasir
                        </label>
                        <select
                            id="sales-user"
                            data-action="SALES-FILTER"
                            className={selectClass}
                            value={filters.user ?? ''}
                            onChange={(e) =>
                                visit({ ...filters, user: e.target.value ? Number(e.target.value) : null })
                            }
                        >
                            <option value="">Semua kasir</option>
                            {cashiers.map((c) => (
                                <option key={c.id} value={c.id}>
                                    {c.name}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
            </div>

            {rows.length === 0 ? (
                <ListEmpty
                    message="Belum ada transaksi pada periode ini."
                    action={
                        filtered ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                data-action="SALES-FILTER"
                                onClick={reset}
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
                        from={sales.from}
                        rowKey={(s) => s.id}
                        href={(s) => show.url({ number: s.number })}
                        openAction="SALES-OPEN"
                        caption="Daftar transaksi"
                        columns={[
                            { key: 'number', label: 'Nomor', cell: (s) => <span className="tabular">{s.number}</span> },
                            { key: 'at', label: 'Waktu', cell: (s) => formatDateTimeCompact(s.at) },
                            ...(can.viewAll ? [{ key: 'cashier', label: 'Kasir', cell: (s: Row) => s.cashier }] : []),
                            {
                                key: 'lines',
                                label: 'Barang',
                                align: 'right' as const,
                                cell: (s: Row) => s.lines,
                            },
                            {
                                key: 'status',
                                label: 'Status',
                                cell: (s: Row) => (
                                    <span className="flex flex-wrap items-center gap-1.5">
                                        <StatusBadge status={s.status} />
                                        {s.returned && <span className="text-xs text-muted-foreground">Ada retur</span>}
                                    </span>
                                ),
                            },
                            {
                                key: 'total',
                                label: 'Total',
                                align: 'right' as const,
                                cell: (s: Row) => formatMoney(s.total),
                            },
                        ]}
                        phoneRow={(s) => ({
                            title: <span className="tabular">{s.number}</span>,
                            figure: formatMoney(s.total),
                            secondary: [
                                formatTime(s.at),
                                can.viewAll ? s.cashier : null,
                                s.status === 'VOIDED' ? SALE_STATUS_LABEL.VOIDED : null,
                                s.returned ? 'Ada retur' : null,
                            ]
                                .filter(Boolean)
                                .join(' · '),
                        })}
                    />

                    <div className="flex flex-col items-center gap-2 px-4 py-6">
                        <p className="tabular text-sm text-muted-foreground">
                            Menampilkan {rows.length} dari {sales.total} transaksi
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
                                data-action="SALES-MORE"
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

SalesIndex.layout = { title: 'Transaksi' };
