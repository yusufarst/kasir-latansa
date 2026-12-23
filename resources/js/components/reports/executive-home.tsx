import { Link } from '@inertiajs/react';
import { ArrowDown, ArrowUp, Equal } from 'lucide-react';
import { type ReactNode, useState } from 'react';

import { DataList } from '@/components/app/data-list';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
import {
    AllDone,
    HomeSkeleton,
    OpenShiftRows,
    QueueRow,
    RecentTime,
    useDelayed,
} from '@/components/reports/home-parts';
import { MixRows, Panel, PanelNote } from '@/components/reports/panel';
import { SetupChecklist } from '@/components/reports/setup-checklist';
import { TrendChart } from '@/components/reports/trend-chart';
import { Button } from '@/components/ui/button';
import { formatMoney, formatQtyUnit, formatTime } from '@/lib/format';
import { thumbUrl } from '@/lib/photo-url';
import { reportHref, salesHref } from '@/lib/report-links';
import {
    BASELINE_LABEL,
    type ExecutiveProps,
    PERIOD_LABEL,
    periodHeading,
    type PeriodKey,
    percentChange,
    signedCount,
    uncountedNote,
} from '@/lib/reports';
import { differenceWord } from '@/lib/shift';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import { edit as productEdit } from '@/routes/products';
import { show as saleShow } from '@/routes/sales';
import { index as shiftsIndex } from '@/routes/shifts';

const PERIODS: PeriodKey[] = ['today', '7d', '30d'];

/** Comparison line under a KPI: arrow and sign, never colour alone (UXD-17). */
function Delta({
    value,
    baseline,
    kind,
    baselineLabel,
}: {
    value: number;
    baseline: number | null;
    kind: 'money' | 'count' | 'cash';
    baselineLabel: string;
}) {
    if (baseline === null) {
        return <span className="text-sm text-muted-foreground">Belum ada pembanding</span>;
    }
    if (kind === 'cash') {
        return (
            <span className="tabular text-sm text-muted-foreground">
                vs {baselineLabel}: {formatMoney(baseline)}
            </span>
        );
    }
    const text = kind === 'count' ? signedCount(value, baseline) : percentChange(value, baseline);
    if (text === null) {
        return (
            <span className="tabular text-sm text-muted-foreground">
                vs {baselineLabel}: {formatMoney(baseline)}
            </span>
        );
    }
    const dir = value === baseline ? 0 : value > baseline ? 1 : -1;
    const Icon = dir === 0 ? Equal : dir > 0 ? ArrowUp : ArrowDown;
    return (
        <span
            className={cn(
                'tabular inline-flex items-center gap-1 text-sm',
                dir > 0 ? 'text-success' : dir < 0 ? 'text-destructive' : 'text-muted-foreground',
            )}
        >
            <Icon className="size-3.5" aria-hidden />
            {dir === 0 && kind === 'money' ? 'Sama' : text} vs {baselineLabel}
        </span>
    );
}

function Kpi({
    label,
    value,
    href,
    action,
    testId,
    edge,
    children,
}: {
    label: string;
    value: string;
    href: string | null;
    action: string;
    testId: string;
    /** Divider classes of this cell in the 2-column phone grid and the 4-column band. */
    edge: string;
    children: ReactNode;
}) {
    const body = (
        <>
            <span className="text-caption block text-muted-foreground">{label}</span>
            <span className="text-figure mt-0.5 block" data-testid={`${testId}-value`}>
                {value}
            </span>
            <span className="mt-0.5 block">{children}</span>
        </>
    );
    const cls = 'block min-h-24 px-4 py-3';
    return (
        <div data-testid={testId} className={cn('min-w-0', edge)}>
            {href ? (
                <Link href={href} data-action={action} className={cn(cls, '[@media(hover:hover)]:hover:bg-accent/60')}>
                    {body}
                </Link>
            ) : (
                <div className={cls}>{body}</div>
            )}
        </div>
    );
}

/** W-12: the Owner's executive Beranda. */
export function ExecutiveHome({ data }: { data: ExecutiveProps }) {
    const { period, kpis, summary, trend, mix, top, attention, openShifts, recent, costing, can, outlet } = data;
    const [now] = useState(() => new Date());
    const [mixTab, setMixTab] = useState<'payments' | 'categories'>('payments');
    const [pending, setPending] = useState(false);
    const loading = useDelayed(pending);
    const baselineLabel = BASELINE_LABEL[period.key];
    const empty = summary.transactions === 0 && summary.returns === 0;
    const reportFor = (tab: string) => (can.reports ? reportHref(tab, period.from, period.to) : null);
    const cashClosed = kpis.cash.closed;
    // BR-09: the payments leave out the shifts whose cash is not counted yet, so their total is their own sum.
    const uncounted = mixTab === 'payments' ? mix.uncounted : 0;
    const mixRows =
        mixTab === 'payments'
            ? mix.payments.map((m) => ({ key: m.method, label: m.method, amount: m.amount }))
            : mix.categories.map((c) => ({ key: c.category, label: c.category, amount: c.amount }));
    const next = period.key === 'today' ? '7d' : period.key === '7d' ? '30d' : null;

    return (
        <PageBody width="full">
            <PageHeader
                title="Beranda"
                context={
                    <>
                        {outlet.name} ·{' '}
                        {period.key === 'today'
                            ? `Hari ini, s.d. ${formatTime(now)} WIB`
                            : periodHeading(period.key, period.from, period.to)}
                    </>
                }
            />

            <SetupChecklist items={data.setup} />

            <div role="group" aria-label="Periode" className="mb-4 flex flex-wrap gap-2">
                {PERIODS.map((p) => (
                    <Link
                        key={p}
                        href={dashboard.url({ query: p === 'today' ? {} : { period: p } })}
                        data-action="HOME-PERIOD"
                        preserveState
                        preserveScroll
                        replace
                        onStart={() => setPending(true)}
                        onFinish={() => setPending(false)}
                        aria-current={period.key === p ? 'true' : undefined}
                        className={cn(
                            'inline-flex h-9 items-center rounded-md border px-4 text-sm font-medium pointer-coarse:h-11',
                            period.key === p
                                ? 'border-primary bg-primary text-primary-foreground'
                                : 'bg-background [@media(hover:hover)]:hover:bg-accent',
                        )}
                    >
                        {PERIOD_LABEL[p]}
                    </Link>
                ))}
            </div>

            {loading ? (
                <HomeSkeleton />
            ) : (
                <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-12" aria-busy={pending || undefined}>
                    <section
                        aria-label="Angka utama"
                        data-testid="kpi-strip"
                        className="grid grid-cols-2 overflow-hidden rounded-lg border bg-background md:col-span-2 lg:order-1 lg:col-span-12 lg:grid-cols-4"
                    >
                        <Kpi
                            testId="kpi-net"
                            edge=""
                            label="Penjualan bersih"
                            value={formatMoney(kpis.net.value)}
                            href={reportFor('summary')}
                            action="HOME-NET-SALES"
                        >
                            <Delta
                                value={kpis.net.value}
                                baseline={kpis.net.baseline}
                                kind="money"
                                baselineLabel={baselineLabel}
                            />
                        </Kpi>
                        <Kpi
                            testId="kpi-count"
                            edge="border-l"
                            label="Transaksi"
                            value={new Intl.NumberFormat('id-ID').format(kpis.transactions.value)}
                            href={can.sales ? salesHref(period.from, period.to) : null}
                            action="HOME-KPI-COUNT"
                        >
                            <Delta
                                value={kpis.transactions.value}
                                baseline={kpis.transactions.baseline}
                                kind="count"
                                baselineLabel={baselineLabel}
                            />
                        </Kpi>
                        <Kpi
                            testId="kpi-average"
                            edge="border-t lg:border-t-0 lg:border-l"
                            label="Rata-rata per transaksi"
                            value={formatMoney(kpis.average.value)}
                            href={reportFor('summary')}
                            action="HOME-KPI-AVG"
                        >
                            <Delta
                                value={kpis.average.value}
                                baseline={kpis.average.baseline}
                                kind="money"
                                baselineLabel={baselineLabel}
                            />
                        </Kpi>
                        <Kpi
                            testId="kpi-cash"
                            edge="border-t border-l lg:border-t-0"
                            label="Selisih kas"
                            value={formatMoney(kpis.cash.value)}
                            href={
                                can.shifts
                                    ? shiftsIndex.url({ query: { status: 'CLOSED', from: period.from, to: period.to } })
                                    : null
                            }
                            action="HOME-KPI-CASH"
                        >
                            <span className="block text-sm text-muted-foreground">
                                {cashClosed === 0
                                    ? 'Belum ada shift ditutup'
                                    : `${kpis.cash.value === 0 ? 'Cocok' : differenceWord(kpis.cash.value)} · ${cashClosed} shift ditutup`}
                            </span>
                            {kpis.cash.recounted > 0 && (
                                <span
                                    className="tabular block text-sm text-muted-foreground"
                                    data-testid="kpi-cash-first"
                                >
                                    {kpis.cash.recounted} shift dihitung ulang · hitungan pertama{' '}
                                    {kpis.cash.first === 0
                                        ? 'cocok'
                                        : `${differenceWord(kpis.cash.first).toLowerCase()} ${formatMoney(Math.abs(kpis.cash.first))}`}
                                </span>
                            )}
                            <Delta
                                value={kpis.cash.value}
                                baseline={kpis.cash.baseline}
                                kind="cash"
                                baselineLabel={baselineLabel}
                            />
                        </Kpi>
                    </section>

                    <div className="min-[1440px]:col-span-4 md:col-span-2 lg:order-3 lg:col-span-5">
                        <Panel
                            title="Perlu perhatian"
                            badge={attention.length > 0 ? `${attention.length} hal` : undefined}
                            testId="attention"
                        >
                            {attention.length === 0 ? (
                                <AllDone>Tidak ada yang perlu diperhatikan saat ini.</AllDone>
                            ) : (
                                <ul className="divide-y">
                                    {attention.map((q) => (
                                        <QueueRow key={`${q.id}-${q.outlet ?? ''}`} queue={q} />
                                    ))}
                                </ul>
                            )}
                        </Panel>
                    </div>

                    <div className="min-[1440px]:col-span-8 md:col-span-2 lg:order-2 lg:col-span-7">
                        <Panel title="Tren penjualan bersih" testId="trend">
                            {empty ? (
                                <EmptyPeriod periodKey={period.key} next={next} />
                            ) : (
                                <div className="px-4 pt-2 pb-2">
                                    <TrendChart
                                        points={trend.points}
                                        unit={trend.unit}
                                        compareLabel={period.key === 'today' ? 'Kemarin' : 'Periode sebelumnya'}
                                    />
                                </div>
                            )}
                        </Panel>
                    </div>

                    {!empty && (
                        <div className="min-[1440px]:col-span-4 md:col-span-2 lg:order-5 lg:col-span-6">
                            <Panel
                                title="Komposisi penjualan"
                                testId="mix"
                                more={
                                    can.reports && mixRows.length > 0
                                        ? {
                                              href: reportHref(
                                                  mixTab === 'payments' ? 'payments' : 'products',
                                                  period.from,
                                                  period.to,
                                              ),
                                              label:
                                                  mixTab === 'payments' ? 'Rincian per metode' : 'Rincian per produk',
                                              action: 'HOME-PAYMENTS',
                                          }
                                        : null
                                }
                            >
                                <div role="group" aria-label="Komposisi menurut" className="flex gap-2 px-4 pb-2">
                                    {(
                                        [
                                            ['payments', 'Metode bayar'],
                                            ['categories', 'Kategori'],
                                        ] as const
                                    ).map(([key, label]) => (
                                        <button
                                            key={key}
                                            type="button"
                                            data-action="HOME-MIX"
                                            aria-pressed={mixTab === key}
                                            onClick={() => setMixTab(key)}
                                            className={cn(
                                                'inline-flex h-8 items-center rounded-md border px-3 text-sm font-medium pointer-coarse:h-11',
                                                mixTab === key
                                                    ? 'border-primary bg-secondary text-secondary-foreground'
                                                    : '[@media(hover:hover)]:hover:bg-accent',
                                            )}
                                        >
                                            {label}
                                        </button>
                                    ))}
                                </div>
                                {mixRows.length === 0 && uncounted === 0 && (
                                    <PanelNote>Belum ada penjualan pada periode ini.</PanelNote>
                                )}
                                {mixRows.length > 0 && (
                                    <MixRows
                                        rows={mixRows}
                                        total={
                                            uncounted > 0 ? mixRows.reduce((sum, r) => sum + r.amount, 0) : summary.net
                                        }
                                        totalLabel={uncounted > 0 ? 'Total' : 'Penjualan bersih'}
                                        testId="mix-rows"
                                    />
                                )}
                                {uncounted > 0 && <PanelNote>{uncountedNote(uncounted)}.</PanelNote>}
                            </Panel>
                        </div>
                    )}

                    {!empty && (
                        <div className="min-[1440px]:col-span-4 md:col-span-2 lg:order-4 lg:col-span-6">
                            <Panel
                                title="Produk terlaris"
                                testId="top"
                                more={
                                    can.reports
                                        ? {
                                              href: reportHref('products', period.from, period.to),
                                              label: 'Laporan',
                                              action: 'HOME-TOP-MORE',
                                          }
                                        : null
                                }
                            >
                                {top.length === 0 ? (
                                    <PanelNote>Belum ada produk terjual.</PanelNote>
                                ) : (
                                    <ol className="divide-y">
                                        {top.map((p, i) => {
                                            const body = (
                                                <>
                                                    <span className="tabular w-5 shrink-0 text-right text-sm text-muted-foreground">
                                                        {i + 1}.
                                                    </span>
                                                    <ProductThumb src={p.photo ? thumbUrl(p.photo) : null} size={40} />
                                                    <span className="min-w-0 flex-1">
                                                        <span className="block truncate font-medium">{p.name}</span>
                                                        <span className="tabular block text-sm text-muted-foreground">
                                                            {formatQtyUnit(p.qtyMilli, p.unit)}
                                                        </span>
                                                    </span>
                                                    <span className="tabular shrink-0 text-sm font-medium">
                                                        {formatMoney(p.amount)}
                                                    </span>
                                                </>
                                            );
                                            const cls = 'flex min-h-14 items-center gap-3 px-4 py-2';
                                            return (
                                                <li key={p.productId} data-testid="top-row">
                                                    {can.products ? (
                                                        <Link
                                                            href={productEdit.url({ product: p.productId })}
                                                            data-action="HOME-TOP-PRODUCT"
                                                            className={cn(
                                                                cls,
                                                                '[@media(hover:hover)]:hover:bg-accent/60',
                                                            )}
                                                        >
                                                            {body}
                                                        </Link>
                                                    ) : (
                                                        <div className={cls}>{body}</div>
                                                    )}
                                                </li>
                                            );
                                        })}
                                    </ol>
                                )}
                            </Panel>
                        </div>
                    )}

                    {can.shifts && (
                        <div className="min-[1440px]:col-span-4 md:col-span-2 lg:order-6 lg:col-span-12">
                            <Panel
                                title="Shift berjalan"
                                testId="shifts"
                                more={{ href: shiftsIndex.url(), label: 'Shift', action: 'HOME-SHIFT-MORE' }}
                            >
                                <OpenShiftRows shifts={openShifts} linked />
                            </Panel>
                        </div>
                    )}

                    {costing && (
                        <div className="md:col-span-2 lg:order-7 lg:col-span-12">
                            <Panel title="HPP dan laba kotor" testId="costing">
                                <dl className="grid grid-cols-2 gap-4 px-4 py-2">
                                    <div>
                                        <dt className="text-caption text-muted-foreground">HPP</dt>
                                        <dd className="text-figure" data-testid="costing-cost">
                                            {formatMoney(costing.cost)}
                                        </dd>
                                    </div>
                                    <div>
                                        <dt className="text-caption text-muted-foreground">Laba kotor</dt>
                                        <dd className="text-figure" data-testid="costing-profit">
                                            {formatMoney(costing.profit)}
                                        </dd>
                                    </div>
                                </dl>
                                {costing.missingLines > 0 && (
                                    <div
                                        className="px-4 pb-2 text-sm text-muted-foreground"
                                        data-testid="costing-missing"
                                    >
                                        <p>
                                            Belum lengkap: {costing.missingLines} baris penjualan belum punya HPP dan
                                            tidak ditaksir.
                                        </p>
                                        <Link
                                            href={reportHref('profit', period.from, period.to)}
                                            data-action="HOME-ATTN-COST"
                                            className="inline-flex min-h-11 items-center text-primary underline underline-offset-4"
                                        >
                                            {costing.missingProducts} produk HPP belum lengkap
                                        </Link>
                                    </div>
                                )}
                            </Panel>
                        </div>
                    )}

                    {can.sales && (
                        <div className="md:col-span-2 lg:order-8 lg:col-span-12">
                            <Panel
                                title="Transaksi terakhir"
                                testId="recent"
                                more={{
                                    href: salesHref(period.to, period.to),
                                    label: 'Penjualan',
                                    action: 'HOME-RECENT-MORE',
                                }}
                            >
                                {recent.length === 0 ? (
                                    <PanelNote>Belum ada transaksi.</PanelNote>
                                ) : (
                                    <DataList
                                        rows={recent}
                                        from={1}
                                        rowKey={(r) => r.number}
                                        href={(r) => saleShow.url({ number: r.number })}
                                        openAction="HOME-RECENT-OPEN"
                                        caption="Transaksi terakhir"
                                        columns={[
                                            { key: 'number', label: 'Nomor', cell: (r) => r.number },
                                            { key: 'at', label: 'Waktu', cell: (r) => <RecentTime at={r.at} /> },
                                            { key: 'cashier', label: 'Kasir', cell: (r) => r.cashier },
                                            {
                                                key: 'total',
                                                label: 'Total',
                                                align: 'right',
                                                cell: (r) => formatMoney(r.total),
                                            },
                                        ]}
                                        phoneRow={(r) => ({
                                            title: r.number,
                                            figure: formatMoney(r.total),
                                            secondary: `${formatTime(r.at)} · ${r.cashier}`,
                                        })}
                                    />
                                )}
                            </Panel>
                        </div>
                    )}
                </div>
            )}
        </PageBody>
    );
}

/** A period without sales (W-12 beranda-kosong): one sentence and the next wider period. */
function EmptyPeriod({ periodKey, next }: { periodKey: PeriodKey; next: PeriodKey | null }) {
    return (
        <div className="flex flex-col items-center gap-3 px-4 py-10 text-center" data-testid="home-empty">
            <p className="text-sm text-muted-foreground">
                {periodKey === 'today' ? 'Belum ada penjualan hari ini.' : 'Belum ada penjualan pada periode ini.'}
            </p>
            {next && (
                <Button asChild variant="outline">
                    <Link
                        href={dashboard.url({ query: { period: next } })}
                        data-action="HOME-PERIOD"
                        preserveState
                        replace
                    >
                        Lihat {next === '7d' ? '7 hari' : '30 hari'} terakhir
                    </Link>
                </Button>
            )}
        </div>
    );
}
