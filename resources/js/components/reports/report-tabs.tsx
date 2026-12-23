import type { ReactNode } from 'react';

import { DataList } from '@/components/app/data-list';
import { ListEmpty } from '@/components/app/list-state';
import { ProductThumb } from '@/components/app/product-thumb';
import { MixRows } from '@/components/reports/panel';
import { Difference, StatusBadge, type ShiftStatus } from '@/components/shifts/shift-status';
import { Badge } from '@/components/ui/badge';
import { formatDate, formatDateTimeCompact, formatMoney, formatQtyUnit } from '@/lib/format';
import { thumbUrl } from '@/lib/photo-url';
import { salesHref } from '@/lib/report-links';
import { RETURN_REASON_LABEL, type Summary, uncountedNote, VOID_REASON_LABEL } from '@/lib/reports';
import { type CashDirection, reasonLabel, STATUS_LABEL } from '@/lib/shift';
import { cn } from '@/lib/utils';
import { show as saleShow } from '@/routes/sales';
import { show as shiftShow } from '@/routes/shifts';
import { show as stockItem } from '@/routes/stock/items';

export type ReportCan = { sales: boolean; shifts: boolean; stock: boolean; costing: boolean };

type ProductRow = {
    productId: number;
    code: string;
    name: string;
    photo: string | null;
    unit: string;
    qtyMilli: number;
    amount: number;
};

/** KASIR-DEF-008: the full count of each list the screen cut; the CSV export holds every row. */
export type ReportMore = { more: Partial<Record<string, number>> };

export type ReportData = {
    summary: { days: { date: string; net: number }[] };
    products: { products: ProductRow[]; categories: { category: string; amount: number }[] } & ReportMore;
    /** `uncounted`: the shifts the tab leaves out because their cash is not counted yet (BR-09). */
    payments: { methods: { method: string; kind: string; amount: number }[]; total: number; uncounted: number };
    shifts: {
        shifts: {
            id: number;
            status: ShiftStatus;
            cashier: string;
            openedAt: string;
            closedAt: string | null;
            sales: number;
            total: number | null;
            expectedCash: number | null;
            countedCash: number | null;
            difference: number | null;
            firstDifference: number | null;
        }[];
        count: number;
        sales: number;
        total: number;
        uncounted: number;
    } & ReportMore;
    cash: {
        days: CashSum[];
        reasons: Omit<CashSum, 'date'>[];
        totalIn: number;
        totalOut: number;
        count: number;
        uncounted: number;
        movements: {
            id: number;
            shift: number;
            date: string;
            direction: CashDirection;
            amount: number;
            reason: string;
            note: string | null;
            at: string;
            user: string;
        }[];
    } & ReportMore;
    returns: {
        returnCount: number;
        returnTotal: number;
        voidCount: number;
        voidTotal: number;
        returns: {
            number: string;
            sale: string;
            amount: number;
            method: string;
            reason: string;
            at: string;
            user: string;
        }[];
        voids: { number: string; total: number; reason: string; at: string; user: string }[];
    } & ReportMore;
    stock: {
        items: {
            productId: number;
            code: string;
            name: string;
            unit: string;
            qtyMilli: number;
            minMilli: number;
            low: boolean;
            value: number | null;
        }[];
        tracked: number;
        low: number;
        totalValue: number | null;
        excluded: {
            productId: number;
            code: string;
            name: string;
            unit: string;
            qtyMilli: number;
            reason: 'inactive' | 'untracked';
            value: number | null;
        }[];
        excludedValue: number | null;
    } & ReportMore;
    profit: {
        costing: { cost: number; profit: number; missingLines: number; missingProducts: number };
        products: (ProductRow & { cost: number; profit: number; costMissing: boolean })[];
    } & ReportMore;
};

const EMPTY = 'Belum ada data pada periode ini.';
type CashSum = { date: string; direction: CashDirection; reason: string; count: number; amount: number };

/** KASIR-DEF-008: a list the screen cut says so, with its full count; the CSV export holds every row. */
function CutNotice({ shown, total, noun }: { shown: number; total: number | undefined; noun: string }) {
    if (total === undefined || total <= shown) return null;
    return (
        <p role="note" data-testid="report-cut" className="border-t px-4 py-2 text-sm text-muted-foreground">
            Menampilkan {shown.toLocaleString('id-ID')} dari {total.toLocaleString('id-ID')} {noun}. Unduh CSV untuk
            daftar lengkap.
        </p>
    );
}

/** Headline figures of a tab: a divided band, two columns on phones. */
function Figures({ items }: { items: { key: string; label: string; value: string; strong?: boolean }[] }) {
    return (
        <dl
            data-testid="report-figures"
            className="mb-4 grid grid-cols-2 gap-px overflow-hidden rounded-lg border bg-border md:grid-cols-3 xl:grid-cols-6"
        >
            {items.map((f) => (
                <div key={f.key} className="bg-background px-4 py-3" data-testid={`fig-${f.key}`}>
                    <dt className="text-caption text-muted-foreground">{f.label}</dt>
                    <dd className={cn('tabular mt-0.5 text-base', f.strong ? 'font-semibold' : 'font-medium')}>
                        {f.value}
                    </dd>
                </div>
            ))}
        </dl>
    );
}

/** The totals row of a table (BR-30): it equals the figure of the same name on Beranda for the period. */
function TotalBar({ label = 'Total', children }: { label?: string; children: ReactNode }) {
    return (
        <div
            data-testid="report-total"
            className="tabular flex flex-wrap items-baseline justify-between gap-x-6 gap-y-1 border-t bg-muted px-4 py-3 text-sm font-semibold"
        >
            <span>{label}</span>
            <span className="flex flex-wrap gap-x-6">{children}</span>
        </div>
    );
}

function Section({ title, count, children }: { title: string; count?: number; children: ReactNode }) {
    return (
        <section aria-label={title} className="mt-6 first:mt-0">
            <h2 className="text-title-section px-4 pb-2 md:px-0">
                {title}
                {count !== undefined && <span className="ml-2 text-sm font-normal text-muted-foreground">{count}</span>}
            </h2>
            <div className="rounded-lg border bg-background">{children}</div>
        </section>
    );
}

export function SummaryTab({
    summary,
    report,
    can,
}: {
    summary: Summary;
    report: ReportData['summary'];
    can: ReportCan;
}) {
    const empty = summary.transactions === 0 && summary.returns === 0 && summary.voided === 0;
    if (empty) return <ListEmpty message={EMPTY} />;
    return (
        <>
            <Figures
                items={[
                    { key: 'gross', label: 'Penjualan kotor', value: formatMoney(summary.gross) },
                    { key: 'discount', label: 'Diskon', value: formatMoney(summary.discount) },
                    { key: 'returns', label: 'Retur', value: formatMoney(summary.returns) },
                    { key: 'net', label: 'Penjualan bersih', value: formatMoney(summary.net), strong: true },
                    {
                        key: 'transactions',
                        label: 'Transaksi',
                        value: new Intl.NumberFormat('id-ID').format(summary.transactions),
                    },
                    { key: 'average', label: 'Rata-rata per transaksi', value: formatMoney(summary.average) },
                ]}
            />
            <div className="rounded-lg border bg-background">
                {report.days.length === 0 ? (
                    <ListEmpty message={EMPTY} />
                ) : (
                    <DataList
                        rows={report.days}
                        from={1}
                        rowKey={(d) => d.date}
                        href={can.sales ? (d) => salesHref(d.date, d.date) : undefined}
                        openAction="RPT-DRILL"
                        caption="Penjualan bersih per tanggal"
                        columns={[
                            { key: 'date', label: 'Tanggal', cell: (d) => formatDate(d.date) },
                            { key: 'net', label: 'Penjualan bersih', align: 'right', cell: (d) => formatMoney(d.net) },
                        ]}
                        phoneRow={(d) => ({ title: formatDate(d.date), figure: formatMoney(d.net) })}
                    />
                )}
                <TotalBar>
                    <span>{formatMoney(summary.net)}</span>
                </TotalBar>
            </div>
            {summary.voided > 0 && (
                <p className="mt-3 text-sm text-muted-foreground" data-testid="voided-note">
                    {summary.voided} transaksi dibatalkan ({formatMoney(summary.voidedTotal)}) tidak dihitung; lihat tab
                    Retur &amp; batal.
                </p>
            )}
        </>
    );
}

function productCells(can: ReportCan) {
    return {
        href: can.stock ? (p: ProductRow) => stockItem.url({ product: p.productId }) : undefined,
        leading: (p: ProductRow) => <ProductThumb src={p.photo ? thumbUrl(p.photo) : null} size={40} />,
    };
}

export function ProductsTab({
    summary,
    report,
    can,
}: {
    summary: Summary;
    report: ReportData['products'];
    can: ReportCan;
}) {
    if (report.products.length === 0) return <ListEmpty message={EMPTY} />;
    const cells = productCells(can);
    return (
        <>
            <Section title="Produk terlaris" count={report.more.products ?? report.products.length}>
                <DataList
                    rows={report.products}
                    from={1}
                    rowKey={(p) => p.productId}
                    href={cells.href}
                    openAction="RPT-DRILL"
                    caption="Penjualan per produk"
                    columns={[
                        {
                            key: 'product',
                            label: 'Produk',
                            cell: (p) => (
                                <span className="flex items-center gap-3">
                                    <ProductThumb src={p.photo ? thumbUrl(p.photo) : null} size={32} />
                                    <span>
                                        {p.name}
                                        <span className="block text-xs font-normal text-muted-foreground">
                                            {p.code}
                                        </span>
                                    </span>
                                </span>
                            ),
                        },
                        {
                            key: 'qty',
                            label: 'Terjual',
                            align: 'right',
                            cell: (p) => formatQtyUnit(p.qtyMilli, p.unit),
                        },
                        {
                            key: 'amount',
                            label: 'Penjualan bersih',
                            align: 'right',
                            cell: (p) => formatMoney(p.amount),
                        },
                    ]}
                    phoneRow={(p) => ({
                        leading: cells.leading(p),
                        title: p.name,
                        figure: formatMoney(p.amount),
                        secondary: `${formatQtyUnit(p.qtyMilli, p.unit)} · ${p.code}`,
                    })}
                />
                <TotalBar>
                    <span>{formatMoney(summary.net)}</span>
                </TotalBar>
                <CutNotice
                    shown={report.products.length}
                    total={report.more.products}
                    noun="produk; total mencakup semua produk"
                />
            </Section>
            <Section title="Kategori" count={report.categories.length}>
                <div className="py-2">
                    <MixRows
                        rows={report.categories.map((c) => ({ key: c.category, label: c.category, amount: c.amount }))}
                        total={summary.net}
                        totalLabel="Penjualan bersih"
                        testId="category-rows"
                    />
                </div>
            </Section>
        </>
    );
}

/** An empty list, or the reason it is empty: every shift of the period still has to be counted (BR-09). */
function EmptyOrUncounted({ uncounted }: { uncounted: number }) {
    return <ListEmpty message={uncounted > 0 ? `${uncountedNote(uncounted)}.` : EMPTY} />;
}

function UncountedNote({ uncounted }: { uncounted: number }) {
    if (uncounted === 0) return null;
    return (
        <p className="px-4 pb-3 text-sm text-muted-foreground" data-testid="uncounted-note">
            {uncountedNote(uncounted)}.
        </p>
    );
}

export function PaymentsTab({ report }: { report: ReportData['payments'] }) {
    if (report.methods.length === 0) return <EmptyOrUncounted uncounted={report.uncounted} />;
    return (
        <Section title="Per metode pembayaran" count={report.methods.length}>
            <div className="py-2">
                <MixRows
                    rows={report.methods.map((m) => ({ key: m.method, label: m.method, amount: m.amount }))}
                    total={report.total}
                    totalLabel={report.uncounted > 0 ? 'Total' : 'Penjualan bersih'}
                    testId="payment-rows"
                />
            </div>
            <p className="px-4 pb-3 text-sm text-muted-foreground">
                Pembayaran dikurangi pengembalian dana per metode.
            </p>
            <UncountedNote uncounted={report.uncounted} />
        </Section>
    );
}

export function ShiftsTab({ report, can }: { report: ReportData['shifts']; can: ReportCan }) {
    const rows = report.shifts;
    if (rows.length === 0) return <ListEmpty message={EMPTY} />;
    return (
        <div className="rounded-lg border bg-background">
            <DataList
                rows={rows}
                from={1}
                rowKey={(s) => s.id}
                href={can.shifts ? (s) => shiftShow.url({ shift: s.id }) : undefined}
                openAction="RPT-DRILL"
                caption="Kasir dan shift"
                columns={[
                    {
                        key: 'shift',
                        label: 'Shift',
                        cell: (s) => (
                            <span className="block">
                                Shift {s.id}
                                <span className="block text-xs font-normal text-muted-foreground">{s.cashier}</span>
                            </span>
                        ),
                    },
                    { key: 'opened', label: 'Buka', cell: (s) => formatDateTimeCompact(s.openedAt) },
                    { key: 'status', label: 'Status', cell: (s) => <StatusBadge status={s.status} /> },
                    { key: 'count', label: 'Transaksi', align: 'right', cell: (s) => s.sales },
                    {
                        key: 'total',
                        label: 'Penjualan',
                        align: 'right',
                        cell: (s) => (s.total === null ? '—' : formatMoney(s.total)),
                    },
                    {
                        key: 'expected',
                        label: 'Kas seharusnya',
                        align: 'right',
                        cell: (s) => (s.expectedCash === null ? '—' : formatMoney(s.expectedCash)),
                    },
                    {
                        key: 'difference',
                        label: 'Selisih',
                        align: 'right',
                        cell: (s) => <Difference value={s.difference} first={s.firstDifference} />,
                    },
                ]}
                phoneRow={(s) => ({
                    title: `Shift ${s.id} · ${s.cashier}`,
                    figure: s.total === null ? '—' : formatMoney(s.total),
                    secondary: (
                        <>
                            {s.sales} transaksi · {STATUS_LABEL[s.status]}
                            {s.difference !== null && (
                                <>
                                    {' · '}
                                    <Difference value={s.difference} first={s.firstDifference} />
                                </>
                            )}
                        </>
                    ),
                })}
            />
            <CutNotice shown={rows.length} total={report.more.shifts} noun="shift; total mencakup semua shift" />
            <TotalBar>
                <span>{report.sales} transaksi</span>
                <span>{formatMoney(report.total)}</span>
            </TotalBar>
            <p className="px-4 py-2 text-sm text-muted-foreground">Shift yang belum ditutup belum punya selisih.</p>
            <UncountedNote uncounted={report.uncounted} />
        </div>
    );
}

const CASH_DIRECTION_LABEL: Record<CashDirection, string> = { in: 'Kas masuk', out: 'Kas keluar' };

/** Kas masuk/keluar (KASIR-GAP-005): Σ per reason, per day and the movements with their notes; the CSV is the same. */
export function CashTab({ report, can }: { report: ReportData['cash']; can: ReportCan }) {
    if (report.count === 0) return <EmptyOrUncounted uncounted={report.uncounted} />;
    const signed = (r: { direction: CashDirection; amount: number }) =>
        formatMoney(r.direction === 'out' ? -r.amount : r.amount);
    return (
        <>
            <Figures
                items={[
                    { key: 'cash-in', label: 'Kas masuk', value: formatMoney(report.totalIn), strong: true },
                    { key: 'cash-out', label: 'Kas keluar', value: formatMoney(report.totalOut), strong: true },
                    { key: 'cash-count', label: 'Jumlah catatan', value: String(report.count) },
                ]}
            />
            <UncountedNote uncounted={report.uncounted} />
            <Section title="Per alasan">
                <DataList
                    rows={report.reasons}
                    from={1}
                    rowKey={(r) => `${r.direction}-${r.reason}`}
                    caption="Kas masuk dan keluar per alasan"
                    columns={[
                        { key: 'direction', label: 'Arah', cell: (r) => CASH_DIRECTION_LABEL[r.direction] },
                        { key: 'reason', label: 'Alasan', cell: (r) => reasonLabel(r.reason) },
                        { key: 'count', label: 'Catatan', align: 'right', cell: (r) => r.count },
                        { key: 'amount', label: 'Total', align: 'right', cell: (r) => formatMoney(r.amount) },
                    ]}
                    phoneRow={(r) => ({
                        title: reasonLabel(r.reason),
                        figure: signed(r),
                        secondary: `${CASH_DIRECTION_LABEL[r.direction]} · ${r.count} catatan`,
                    })}
                />
                <TotalBar>
                    <span>Masuk {formatMoney(report.totalIn)}</span>
                    <span>Keluar {formatMoney(report.totalOut)}</span>
                </TotalBar>
            </Section>
            <Section title="Per hari">
                <DataList
                    rows={report.days}
                    from={1}
                    rowKey={(d) => `${d.date}-${d.direction}-${d.reason}`}
                    caption="Kas masuk dan keluar per hari"
                    columns={[
                        { key: 'date', label: 'Tanggal', cell: (d) => formatDate(d.date) },
                        { key: 'direction', label: 'Arah', cell: (d) => CASH_DIRECTION_LABEL[d.direction] },
                        { key: 'reason', label: 'Alasan', cell: (d) => reasonLabel(d.reason) },
                        { key: 'count', label: 'Catatan', align: 'right', cell: (d) => d.count },
                        { key: 'amount', label: 'Total', align: 'right', cell: (d) => formatMoney(d.amount) },
                    ]}
                    phoneRow={(d) => ({
                        title: formatDate(d.date),
                        figure: signed(d),
                        secondary: `${reasonLabel(d.reason)} · ${d.count} catatan`,
                    })}
                />
            </Section>
            <Section title="Daftar catatan" count={report.movements.length}>
                <DataList
                    rows={report.movements}
                    from={1}
                    rowKey={(m) => m.id}
                    href={can.shifts ? (m) => shiftShow.url({ shift: m.shift }) : undefined}
                    openAction="RPT-DRILL"
                    caption="Daftar kas masuk dan keluar"
                    columns={[
                        { key: 'at', label: 'Waktu', cell: (m) => formatDateTimeCompact(m.at) },
                        { key: 'shift', label: 'Shift', cell: (m) => `Shift ${m.shift} · ${m.user}` },
                        {
                            key: 'reason',
                            label: 'Alasan',
                            cell: (m) => (
                                <span className="block">
                                    {CASH_DIRECTION_LABEL[m.direction]} · {reasonLabel(m.reason)}
                                    {m.note && (
                                        <span className="block text-xs font-normal break-words text-muted-foreground">
                                            {m.note}
                                        </span>
                                    )}
                                </span>
                            ),
                        },
                        { key: 'amount', label: 'Jumlah', align: 'right', cell: (m) => signed(m) },
                    ]}
                    phoneRow={(m) => ({
                        title: `${CASH_DIRECTION_LABEL[m.direction]} · ${reasonLabel(m.reason)}`,
                        figure: signed(m),
                        secondary: [formatDateTimeCompact(m.at), `Shift ${m.shift} · ${m.user}`, m.note]
                            .filter(Boolean)
                            .join(' · '),
                    })}
                />
                <CutNotice
                    shown={report.movements.length}
                    total={report.more.movements}
                    noun="catatan terbaru; jumlah per alasan dan per hari menghitung semua"
                />
            </Section>
        </>
    );
}

export function ReturnsTab({ report, can }: { report: ReportData['returns']; can: ReportCan }) {
    if (report.returns.length === 0 && report.voids.length === 0) return <ListEmpty message={EMPTY} />;
    return (
        <>
            <Section title="Retur" count={report.returnCount}>
                {report.returns.length === 0 ? (
                    <ListEmpty message={EMPTY} />
                ) : (
                    <>
                        <DataList
                            rows={report.returns}
                            from={1}
                            rowKey={(r) => r.number}
                            href={can.sales ? (r) => saleShow.url({ number: r.sale }) : undefined}
                            openAction="RPT-DRILL"
                            caption="Retur"
                            columns={[
                                { key: 'number', label: 'Retur', cell: (r) => r.number },
                                { key: 'sale', label: 'Transaksi', cell: (r) => r.sale },
                                {
                                    key: 'reason',
                                    label: 'Alasan',
                                    cell: (r) => RETURN_REASON_LABEL[r.reason] ?? r.reason,
                                },
                                { key: 'at', label: 'Waktu', cell: (r) => formatDateTimeCompact(r.at) },
                                { key: 'method', label: 'Dikembalikan lewat', cell: (r) => r.method },
                                { key: 'amount', label: 'Jumlah', align: 'right', cell: (r) => formatMoney(r.amount) },
                            ]}
                            phoneRow={(r) => ({
                                title: r.number,
                                figure: formatMoney(r.amount),
                                secondary: `${r.sale} · ${RETURN_REASON_LABEL[r.reason] ?? r.reason} · ${r.method}`,
                            })}
                        />
                        <CutNotice shown={report.returns.length} total={report.more.returns} noun="retur terbaru" />
                        <TotalBar>
                            <span>{formatMoney(report.returnTotal)}</span>
                        </TotalBar>
                    </>
                )}
            </Section>
            <Section title="Transaksi dibatalkan" count={report.voidCount}>
                {report.voids.length === 0 ? (
                    <ListEmpty message={EMPTY} />
                ) : (
                    <>
                        <DataList
                            rows={report.voids}
                            from={1}
                            rowKey={(v) => v.number}
                            href={can.sales ? (v) => saleShow.url({ number: v.number }) : undefined}
                            openAction="RPT-DRILL"
                            caption="Transaksi dibatalkan"
                            columns={[
                                { key: 'number', label: 'Transaksi', cell: (v) => v.number },
                                {
                                    key: 'reason',
                                    label: 'Alasan',
                                    cell: (v) => VOID_REASON_LABEL[v.reason] ?? v.reason,
                                },
                                { key: 'at', label: 'Waktu', cell: (v) => formatDateTimeCompact(v.at) },
                                { key: 'user', label: 'Dibatalkan oleh', cell: (v) => v.user },
                                { key: 'total', label: 'Total', align: 'right', cell: (v) => formatMoney(v.total) },
                            ]}
                            phoneRow={(v) => ({
                                title: v.number,
                                figure: formatMoney(v.total),
                                secondary: `${VOID_REASON_LABEL[v.reason] ?? v.reason} · ${v.user}`,
                            })}
                        />
                        <CutNotice shown={report.voids.length} total={report.more.voids} noun="pembatalan terbaru" />
                        <TotalBar>
                            <span>{formatMoney(report.voidTotal)}</span>
                        </TotalBar>
                    </>
                )}
            </Section>
        </>
    );
}

export function StockTab({ report, can }: { report: ReportData['stock']; can: ReportCan }) {
    if (report.items.length === 0 && report.excluded.length === 0)
        return <ListEmpty message="Belum ada produk dengan stok terlacak." />;
    return (
        <>
            <Figures
                items={[
                    { key: 'low', label: 'Stok menipis', value: `${report.low} produk`, strong: true },
                    { key: 'tracked', label: 'Produk terlacak', value: report.tracked.toLocaleString('id-ID') },
                    ...(report.totalValue !== null
                        ? [{ key: 'value', label: 'Nilai stok', value: formatMoney(report.totalValue) }]
                        : []),
                ]}
            />
            <div className="rounded-lg border bg-background">
                <DataList
                    rows={report.items}
                    from={1}
                    rowKey={(i) => i.productId}
                    href={can.stock ? (i) => stockItem.url({ product: i.productId }) : undefined}
                    openAction="RPT-DRILL"
                    caption="Stok per produk"
                    columns={[
                        {
                            key: 'product',
                            label: 'Produk',
                            cell: (i) => (
                                <span className="block">
                                    {i.name}
                                    <span className="block text-xs font-normal text-muted-foreground">{i.code}</span>
                                </span>
                            ),
                        },
                        { key: 'qty', label: 'Stok', align: 'right', cell: (i) => formatQtyUnit(i.qtyMilli, i.unit) },
                        {
                            key: 'min',
                            label: 'Minimum',
                            align: 'right',
                            cell: (i) => (i.minMilli > 0 ? formatQtyUnit(i.minMilli, i.unit) : '—'),
                        },
                        { key: 'state', label: 'Status', cell: (i) => (i.low ? <LowBadge /> : null) },
                        ...(can.costing
                            ? [
                                  {
                                      key: 'value',
                                      label: 'Nilai',
                                      align: 'right' as const,
                                      cell: (i: ReportData['stock']['items'][number]) =>
                                          i.value === null ? '—' : formatMoney(i.value),
                                  },
                              ]
                            : []),
                    ]}
                    phoneRow={(i) => ({
                        title: i.name,
                        figure: formatQtyUnit(i.qtyMilli, i.unit),
                        secondary: (
                            <>
                                {i.minMilli > 0 ? `min ${formatQtyUnit(i.minMilli, i.unit)}` : i.code}
                                {i.low && <span className="ml-1 font-medium text-warning"> · menipis</span>}
                            </>
                        ),
                    })}
                />
                <CutNotice
                    shown={report.items.length}
                    total={report.more.items}
                    noun="produk; stok menipis dan nilai stok menghitung semua"
                />
                {report.totalValue !== null && (
                    <TotalBar label="Nilai stok">
                        <span>{formatMoney(report.totalValue)}</span>
                    </TotalBar>
                )}
            </div>
            {report.excluded.length > 0 && <ExcludedStock report={report} />}
        </>
    );
}

const EXCLUDED_REASON: Record<'inactive' | 'untracked', string> = {
    inactive: 'Nonaktif',
    untracked: 'Stok tidak dilacak',
};

/** KASIR-GAP-014: balances the stock value leaves out, shown apart so nothing disappears from view. */
function ExcludedStock({ report }: { report: ReportData['stock'] }) {
    return (
        <Section title="Di luar nilai stok" count={report.more.excluded ?? report.excluded.length}>
            <p className="px-4 pt-3 text-sm text-muted-foreground">
                Produk nonaktif atau yang stoknya tidak dilacak tapi masih punya saldo. Koreksi ke 0 lewat Hitung stok.
            </p>
            <DataList
                rows={report.excluded}
                from={1}
                rowKey={(i) => i.productId}
                caption="Stok di luar nilai stok"
                columns={[
                    {
                        key: 'product',
                        label: 'Produk',
                        cell: (i) => (
                            <span className="block">
                                {i.name}
                                <span className="block text-xs font-normal text-muted-foreground">{i.code}</span>
                            </span>
                        ),
                    },
                    { key: 'reason', label: 'Keterangan', cell: (i) => EXCLUDED_REASON[i.reason] },
                    { key: 'qty', label: 'Stok', align: 'right', cell: (i) => formatQtyUnit(i.qtyMilli, i.unit) },
                    ...(report.excludedValue !== null
                        ? [
                              {
                                  key: 'value',
                                  label: 'Nilai',
                                  align: 'right' as const,
                                  cell: (i: ReportData['stock']['excluded'][number]) =>
                                      i.value === null ? '—' : formatMoney(i.value),
                              },
                          ]
                        : []),
                ]}
                phoneRow={(i) => ({
                    title: i.name,
                    figure: formatQtyUnit(i.qtyMilli, i.unit),
                    secondary: `${EXCLUDED_REASON[i.reason]} · ${i.code}`,
                })}
            />
            <CutNotice shown={report.excluded.length} total={report.more.excluded} noun="produk" />
            {report.excludedValue !== null && (
                <TotalBar label="Nilai di luar nilai stok">
                    <span>{formatMoney(report.excludedValue)}</span>
                </TotalBar>
            )}
        </Section>
    );
}

function LowBadge() {
    return <Badge className="border-transparent bg-warning-tint text-warning">Menipis</Badge>;
}

export function ProfitTab({
    summary,
    report,
    can,
}: {
    summary: Summary;
    report: ReportData['profit'];
    can: ReportCan;
}) {
    const { costing, products } = report;
    if (products.length === 0) return <ListEmpty message={EMPTY} />;
    const cells = productCells(can);
    return (
        <>
            <Figures
                items={[
                    { key: 'net', label: 'Penjualan bersih', value: formatMoney(summary.net) },
                    { key: 'cost', label: 'HPP', value: formatMoney(costing.cost) },
                    { key: 'profit', label: 'Laba kotor', value: formatMoney(costing.profit), strong: true },
                ]}
            />
            {costing.missingLines > 0 && (
                <p
                    role="note"
                    data-testid="profit-missing"
                    className="mb-4 rounded-lg border border-warning/30 bg-warning-tint px-4 py-3 text-sm text-warning"
                >
                    Belum lengkap: {costing.missingLines} baris penjualan di {costing.missingProducts} produk belum
                    punya HPP. Biaya yang hilang tidak ditaksir.
                </p>
            )}
            <div className="rounded-lg border bg-background">
                <DataList
                    rows={products}
                    from={1}
                    rowKey={(p) => p.productId}
                    href={cells.href}
                    openAction="RPT-DRILL"
                    caption="Laba kotor per produk"
                    columns={[
                        {
                            key: 'product',
                            label: 'Produk',
                            cell: (p) => (
                                <span className="block">
                                    {p.name}
                                    {p.costMissing && <MissingBadge />}
                                </span>
                            ),
                        },
                        {
                            key: 'amount',
                            label: 'Penjualan bersih',
                            align: 'right',
                            cell: (p) => formatMoney(p.amount),
                        },
                        {
                            key: 'cost',
                            label: 'HPP',
                            align: 'right',
                            cell: (p) => (p.costMissing ? '—' : formatMoney(p.cost)),
                        },
                        {
                            key: 'profit',
                            label: 'Laba kotor',
                            align: 'right',
                            cell: (p) => (p.costMissing ? '—' : formatMoney(p.profit)),
                        },
                    ]}
                    phoneRow={(p) => ({
                        leading: cells.leading(p),
                        title: p.name,
                        figure: p.costMissing ? 'HPP belum lengkap' : formatMoney(p.profit),
                        secondary: `Penjualan ${formatMoney(p.amount)}${p.costMissing ? '' : ` · HPP ${formatMoney(p.cost)}`}`,
                    })}
                />
                <CutNotice
                    shown={products.length}
                    total={report.more.products}
                    noun="produk; total mencakup semua produk"
                />
                <TotalBar>
                    <span>{formatMoney(summary.net)}</span>
                    <span>{formatMoney(costing.cost)}</span>
                    <span>{formatMoney(costing.profit)}</span>
                </TotalBar>
            </div>
        </>
    );
}

function MissingBadge() {
    return <Badge className="ml-2 border-transparent bg-warning-tint text-warning">HPP belum lengkap</Badge>;
}
