import { Head, router, usePage } from '@inertiajs/react';
import { type ReactNode, useEffect, useRef, useState } from 'react';

import { DataList } from '@/components/app/data-list';
import { ListEmpty } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { SalesTabs } from '@/components/app/sales-tabs';
import { Difference, type ShiftStatus as Status, StatusBadge } from '@/components/shifts/shift-status';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { formatDateTimeCompact } from '@/lib/format';
import { getJson } from '@/lib/http';
import { STATUS_LABEL } from '@/lib/shift';
import { cn } from '@/lib/utils';
import { index, show } from '@/routes/shifts';

type Row = {
    id: number;
    status: Status;
    cashier: string;
    date: string;
    openedAt: string;
    closedAt: string | null;
    difference: number | null;
    firstDifference: number | null;
};

type Page = { from: number; total: number; data: Row[]; nextPage: number | null };
type Filters = { from: string | null; to: string | null; status: Status | null; user: number | null };

type Props = {
    shifts: Page;
    filters: Filters;
    cashiers: { id: number; name: string }[];
    can: { manage: boolean };
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-base text-foreground outline-none transition-[border-color] duration-[var(--dur-fast)] focus-visible:border-ring pointer-coarse:h-11 md:text-sm';

function toQuery(filters: Filters, extra: Record<string, string> = {}): Record<string, string> {
    const query: Record<string, string> = {};
    if (filters.from) query.from = filters.from;
    if (filters.to) query.to = filters.to;
    if (filters.status) query.status = filters.status;
    if (filters.user !== null) query.user = String(filters.user);
    return { ...query, ...extra };
}

/** SCR-SHIFTS, Shift (Transaksi): own shifts for a Kasir, every shift of the outlet with shift.manage (R4). */
export default function ShiftsIndex({ shifts, filters, cashiers, can }: Props) {
    const errors = usePage().props.errors as Record<string, string | undefined>;

    // "Muat lebih banyak" appends to the first page; a new result set starts over.
    const [more, setMore] = useState<{ rows: Row[]; next: number | null }>({ rows: [], next: shifts.nextPage });
    const [seen, setSeen] = useState(shifts);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    if (shifts !== seen) {
        setSeen(shifts);
        setMore({ rows: [], next: shifts.nextPage });
        setLoading(false);
        setFailed(false);
    }
    const current = useRef(shifts);
    useEffect(() => {
        current.current = shifts;
    }, [shifts]);

    const rows = [...shifts.data, ...more.rows];
    const hasFilters = filters.from !== null || filters.to !== null || filters.status !== null || filters.user !== null;

    const visit = (next: Filters) => {
        router.get(index.url({ query: toQuery(next) }), {}, { preserveState: true, replace: true });
    };

    const loadMore = async () => {
        if (more.next === null || loading) return;
        const origin = shifts;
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

    const clearAction: ReactNode = hasFilters ? (
        <Button
            variant="outline"
            size="sm"
            data-action="SHIFTS-FILTER"
            onClick={() => visit({ from: null, to: null, status: null, user: null })}
        >
            Hapus filter
        </Button>
    ) : undefined;

    return (
        <PageBody width="full">
            <Head title="Shift" />
            <PageHeader
                title="Shift"
                context={can.manage ? `${shifts.total} shift di outlet ini` : `${shifts.total} shift Anda`}
            />
            <SalesTabs current="shifts" />

            <div
                role="group"
                aria-label="Filter shift"
                className={cn(
                    'mb-4 grid gap-3 sm:grid-cols-2',
                    can.manage ? 'lg:grid-cols-4' : 'lg:grid-cols-3',
                    'lg:max-w-4xl',
                )}
            >
                <div className="grid gap-1.5">
                    <label htmlFor="shift-from" className="text-sm font-medium">
                        Dari tanggal
                    </label>
                    <Input
                        id="shift-from"
                        type="date"
                        data-action="SHIFTS-FILTER"
                        value={filters.from ?? ''}
                        onChange={(e) => visit({ ...filters, from: e.target.value || null })}
                    />
                </div>
                <div className="grid gap-1.5">
                    <label htmlFor="shift-to" className="text-sm font-medium">
                        Sampai tanggal
                    </label>
                    <Input
                        id="shift-to"
                        type="date"
                        data-action="SHIFTS-FILTER"
                        aria-invalid={errors.to ? true : undefined}
                        aria-describedby={errors.to ? 'shift-to-err' : undefined}
                        value={filters.to ?? ''}
                        onChange={(e) => visit({ ...filters, to: e.target.value || null })}
                    />
                    {errors.to && (
                        <p id="shift-to-err" role="alert" className="text-sm text-destructive">
                            {errors.to}
                        </p>
                    )}
                </div>
                <div className="grid gap-1.5">
                    <label htmlFor="shift-status" className="text-sm font-medium">
                        Status
                    </label>
                    <select
                        id="shift-status"
                        data-action="SHIFTS-FILTER"
                        className={selectClass}
                        value={filters.status ?? ''}
                        onChange={(e) => visit({ ...filters, status: (e.target.value || null) as Status | null })}
                    >
                        <option value="">Semua status</option>
                        <option value="OPEN">{STATUS_LABEL.OPEN}</option>
                        <option value="COUNTED">{STATUS_LABEL.COUNTED}</option>
                        <option value="CLOSED">{STATUS_LABEL.CLOSED}</option>
                    </select>
                </div>
                {can.manage && (
                    <div className="grid gap-1.5">
                        <label htmlFor="shift-user" className="text-sm font-medium">
                            Kasir
                        </label>
                        <select
                            id="shift-user"
                            data-action="SHIFTS-FILTER"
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
                <ListEmpty message="Belum ada shift pada periode ini." action={clearAction} />
            ) : (
                <>
                    <DataList
                        rows={rows}
                        from={shifts.from}
                        rowKey={(s) => s.id}
                        href={(s) => show.url({ shift: s.id })}
                        openAction="SHIFTS-OPEN"
                        caption="Daftar shift"
                        columns={[
                            {
                                key: 'shift',
                                label: 'Shift',
                                cell: (s) => (
                                    <span className="block">
                                        Shift {s.id}
                                        {can.manage && (
                                            <span className="block text-xs font-normal text-muted-foreground">
                                                {s.cashier}
                                            </span>
                                        )}
                                    </span>
                                ),
                            },
                            { key: 'opened', label: 'Buka', cell: (s) => formatDateTimeCompact(s.openedAt) },
                            {
                                key: 'closed',
                                label: 'Tutup',
                                cell: (s) => (s.closedAt ? formatDateTimeCompact(s.closedAt) : '—'),
                            },
                            { key: 'status', label: 'Status', cell: (s) => <StatusBadge status={s.status} /> },
                            {
                                key: 'difference',
                                label: 'Selisih',
                                align: 'right',
                                cell: (s) => <Difference value={s.difference} first={s.firstDifference} />,
                            },
                        ]}
                        phoneRow={(s) => ({
                            title: can.manage ? `Shift ${s.id} · ${s.cashier}` : `Shift ${s.id}`,
                            figure: <Difference value={s.difference} first={s.firstDifference} />,
                            secondary: `${formatDateTimeCompact(s.openedAt)} · ${STATUS_LABEL[s.status]}`,
                        })}
                    />

                    <div className="flex flex-col items-center gap-2 px-4 py-6">
                        <p className="tabular text-sm text-muted-foreground">
                            Menampilkan {rows.length} dari {shifts.total} shift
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
                                data-action="SHIFTS-FILTER"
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

ShiftsIndex.layout = { title: 'Shift' };
