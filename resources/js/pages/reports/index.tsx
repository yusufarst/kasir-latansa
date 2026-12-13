import { Head, Link, router, usePage } from '@inertiajs/react';
import { Download, Printer } from 'lucide-react';
import { useState } from 'react';

import { PageBody, PageHeader } from '@/components/app/page-header';
import {
    CashTab,
    PaymentsTab,
    ProductsTab,
    ProfitTab,
    type ReportCan,
    type ReportData,
    ReturnsTab,
    ShiftsTab,
    StockTab,
    SummaryTab,
} from '@/components/reports/report-tabs';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { todayWib } from '@/lib/format';
import {
    addDays,
    detectPreset,
    inclusiveDays,
    MAX_RANGE_DAYS,
    periodText,
    PRESET_LABEL,
    type Preset,
    presetRange,
    REPORT_TAB_LABEL,
    type Summary,
} from '@/lib/reports';
import { cn } from '@/lib/utils';
import { exportMethod, index } from '@/routes/reports';

type Tab = keyof ReportData;

type Props = {
    tab: Tab;
    period: { from: string; to: string };
    tabs: Tab[];
    summary: Summary;
    report: ReportData[Tab];
    can: ReportCan;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-base text-foreground outline-none transition-[border-color] duration-[var(--dur-fast)] focus-visible:border-ring pointer-coarse:h-11 md:text-sm';

const PRESETS: Preset[] = ['today', 'yesterday', '7d', 'month', 'lastMonth', 'custom'];

/** SCR-REPORTS, Laporan (W-13): one tab at a time for a WIB period of at most 366 days (BR-30). */
export default function ReportsIndex({ tab, period, tabs, summary, report, can }: Props) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const today = todayWib();
    const detected = detectPreset(period.from, period.to, today);

    // The chosen preset follows the server's period; "Pilih tanggal" stays open while the user edits dates.
    const [seen, setSeen] = useState(period);
    const [custom, setCustom] = useState(detected === 'custom');
    const [draft, setDraft] = useState(period);
    const [clientError, setClientError] = useState<string | null>(null);
    if (seen.from !== period.from || seen.to !== period.to) {
        setSeen(period);
        setDraft(period);
        setClientError(null);
        setCustom(detectPreset(period.from, period.to, today) === 'custom');
    }

    const visit = (next: { from: string; to: string }, nextTab: Tab = tab) => {
        router.get(
            index.url({ query: { tab: nextTab, from: next.from, to: next.to } }),
            {},
            { preserveState: true, replace: true },
        );
    };

    const choosePreset = (preset: Preset) => {
        if (preset === 'custom') {
            setCustom(true);
            return;
        }
        setCustom(false);
        visit(presetRange(preset, today));
    };

    const changeDate = (key: 'from' | 'to', value: string) => {
        const next = { ...draft, [key]: value };
        setDraft(next);
        if (!next.from || !next.to) return;
        if (next.from > next.to) {
            setClientError('Tanggal akhir sebelum tanggal awal.');
            return;
        }
        if (inclusiveDays(next.from, next.to) > MAX_RANGE_DAYS) {
            setClientError(`Rentang tanggal paling lama ${MAX_RANGE_DAYS} hari.`);
            return;
        }
        setClientError(null);
        visit(next);
    };

    const select: Preset = custom ? 'custom' : detected;
    const error = clientError ?? errors.to ?? errors.from ?? null;

    return (
        <PageBody width="full">
            <Head title="Laporan" />
            <PageHeader
                title="Laporan"
                context={periodText(period.from, period.to)}
                actions={
                    <div data-print="hide" className="flex flex-wrap items-center gap-2">
                        {/* RPT-EXPORT: a plain GET download of the tab, period and outlet on screen. */}
                        <Button asChild variant="outline">
                            <a
                                href={exportMethod.url({ query: { tab, from: period.from, to: period.to } })}
                                download
                                data-action="RPT-EXPORT"
                            >
                                <Download aria-hidden />
                                Unduh CSV
                            </a>
                        </Button>
                        <Button type="button" variant="outline" data-action="RPT-PRINT" onClick={() => window.print()}>
                            <Printer aria-hidden />
                            Cetak
                        </Button>
                    </div>
                }
            />

            <p className="mb-3 hidden text-sm font-medium print:block">{REPORT_TAB_LABEL[tab]}</p>

            <div
                data-print="hide"
                role="group"
                aria-label="Pilihan periode laporan"
                className="mb-4 grid gap-3 sm:grid-cols-2 lg:max-w-3xl lg:grid-cols-3"
            >
                <div className="grid gap-1.5">
                    <label htmlFor="rpt-preset" className="text-sm font-medium">
                        Periode
                    </label>
                    <select
                        id="rpt-preset"
                        data-action="RPT-PERIOD"
                        className={selectClass}
                        value={select}
                        onChange={(e) => choosePreset(e.target.value as Preset)}
                    >
                        {PRESETS.map((p) => (
                            <option key={p} value={p}>
                                {PRESET_LABEL[p]}
                            </option>
                        ))}
                    </select>
                </div>
                {select === 'custom' && (
                    <>
                        <div className="grid gap-1.5">
                            <label htmlFor="rpt-from" className="text-sm font-medium">
                                Dari tanggal
                            </label>
                            <Input
                                id="rpt-from"
                                type="date"
                                data-action="RPT-PERIOD"
                                max={draft.to || undefined}
                                min={draft.to ? addDays(draft.to, -(MAX_RANGE_DAYS - 1)) : undefined}
                                value={draft.from}
                                aria-invalid={error ? true : undefined}
                                aria-describedby={error ? 'rpt-error' : undefined}
                                onChange={(e) => changeDate('from', e.target.value)}
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <label htmlFor="rpt-to" className="text-sm font-medium">
                                Sampai tanggal
                            </label>
                            <Input
                                id="rpt-to"
                                type="date"
                                data-action="RPT-PERIOD"
                                min={draft.from || undefined}
                                value={draft.to}
                                aria-invalid={error ? true : undefined}
                                aria-describedby={error ? 'rpt-error' : undefined}
                                onChange={(e) => changeDate('to', e.target.value)}
                            />
                        </div>
                    </>
                )}
                {error && (
                    <p id="rpt-error" role="alert" className="text-sm text-destructive sm:col-span-2 lg:col-span-3">
                        {error}
                    </p>
                )}
            </div>

            <nav aria-label="Tab laporan" data-print="hide" className="mb-4">
                <ul className="flex flex-wrap gap-2">
                    {tabs.map((t) => (
                        <li key={t}>
                            <Link
                                href={index.url({ query: { tab: t, from: period.from, to: period.to } })}
                                data-action="RPT-TAB"
                                aria-current={t === tab ? 'page' : undefined}
                                className={cn(
                                    'inline-flex h-9 items-center rounded-md border px-3 text-sm font-medium pointer-coarse:h-11',
                                    t === tab
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'bg-background [@media(hover:hover)]:hover:bg-accent',
                                )}
                            >
                                {REPORT_TAB_LABEL[t]}
                            </Link>
                        </li>
                    ))}
                </ul>
            </nav>

            <div data-testid="report-body" data-tab={tab}>
                {tab === 'summary' && (
                    <SummaryTab summary={summary} report={report as ReportData['summary']} can={can} />
                )}
                {tab === 'products' && (
                    <ProductsTab summary={summary} report={report as ReportData['products']} can={can} />
                )}
                {tab === 'payments' && <PaymentsTab summary={summary} report={report as ReportData['payments']} />}
                {tab === 'shifts' && <ShiftsTab report={report as ReportData['shifts']} can={can} />}
                {tab === 'cash' && <CashTab report={report as ReportData['cash']} can={can} />}
                {tab === 'returns' && <ReturnsTab report={report as ReportData['returns']} can={can} />}
                {tab === 'stock' && <StockTab report={report as ReportData['stock']} can={can} />}
                {tab === 'profit' && <ProfitTab summary={summary} report={report as ReportData['profit']} can={can} />}
            </div>
        </PageBody>
    );
}

ReportsIndex.layout = { title: 'Laporan' };
