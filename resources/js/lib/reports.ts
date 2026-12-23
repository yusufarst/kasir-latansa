// Shared types and pure helpers of Beranda (SCR-HOME) and Laporan (SCR-REPORTS). Money stays integer
// rupiah; percentages and chart geometry are display-only and never feed back into any figure.
import { formatDate, formatMoney } from '@/lib/format';

export type Summary = {
    gross: number;
    discount: number;
    returns: number;
    net: number;
    transactions: number;
    average: number;
    voided: number;
    voidedTotal: number;
};

export type Costing = { cost: number; profit: number; missingLines: number; missingProducts: number };

export type TopProduct = {
    productId: number;
    code: string;
    name: string;
    photo: string | null;
    unit: string;
    qtyMilli: number;
    amount: number;
};

export type OpenShift = {
    id: number;
    status: 'OPEN' | 'COUNTED';
    openedAt: string;
    cashier: string;
    outlet: string | null;
    /** Null while the shift is OPEN, for every viewer: the count is blind until it is counted (BR-09). */
    expectedCash: number | null;
};

export type HomeCan = {
    reports: boolean;
    sales: boolean;
    shifts: boolean;
    stock: boolean;
    receive: boolean;
    issue: boolean;
    count: boolean;
    products: boolean;
};

/** A work queue or attention item as the server composes it: the count its list shows and where it opens. */
export type Queue = {
    id: string;
    count: number;
    route: string;
    params: Record<string, string | number>;
    outlet?: string | null;
    total?: number;
    /** HOME-ATTN-CASH: shifts recounted after a first count that did not match (KASIR-GAP-009). */
    recounted?: number;
    /** HOME-ATTN-BACKUP: the warning codes of Backup & Pemulihan (docs/09 §6.4). */
    warnings?: string[];
};

/** One step of the setup checklist (HOME-SETUP); `done` is null for the device test, which the browser decides. */
export type SetupItem = {
    key: 'outlet' | 'users' | 'products' | 'stock' | 'device';
    label: string;
    hint: string;
    done: boolean | null;
    href: string;
    extra: { label: string; href: string } | null;
};

/** The presets of App\Support\Reports\DateRange and `custom` (VS16-B, docs/DASHBOARD-DATA-CONTRACTS.md §2). */
export type PeriodKey =
    | 'today'
    | 'yesterday'
    | '7d'
    | '30d'
    | 'this_month'
    | 'last_month'
    | 'this_quarter'
    | 'this_year'
    | 'last_year'
    | 'custom';

export type Kpi = { value: number; baseline: number | null };

/** The resolved range; `error` holds the Indonesian reason when the requested range was refused and today is shown. */
export type DateRangeProps = {
    key: PeriodKey;
    from: string;
    to: string;
    days: number;
    baselineFrom: string;
    baselineTo: string;
    baselineUntil: string | null;
    granularity: 'hour' | 'day' | 'month';
    partial: boolean;
    query: Record<string, string>;
    presets: Exclude<PeriodKey, 'custom'>[];
    maxDays: number;
    earliest: string;
    error: { field: 'period' | 'from' | 'to'; message: string } | null;
};

/** Stock health of the outlet in scope (stock.view); `value` only with costing. */
export type StockHealth = {
    tracked: number;
    empty: number;
    negative: number;
    low: number;
    inStock: { numerator: number; denominator: number };
    value: number | null;
    drilldown: { route: 'stock.index'; filters: ('low' | 'empty' | 'negative')[] };
};

export type ExecutiveProps = {
    composition: 'executive';
    period: { key: PeriodKey; from: string; to: string; baselineFrom: string; baselineTo: string };
    range: DateRangeProps;
    kpis: {
        net: Kpi;
        transactions: Kpi;
        average: Kpi;
        cash: Kpi & { closed: number; first: number; recounted: number };
        gross: Kpi;
        discount: Kpi;
        returns: Kpi;
    };
    summary: Summary;
    trend: {
        unit: 'hour' | 'day' | 'month';
        points: { label: string; value: number | null; baseline: number | null; final: boolean }[];
    };
    mix: {
        /** The shifts whose cash is counted; `uncounted` is how many shifts are left out (BR-09). */
        payments: { method: string; kind: string; amount: number }[];
        uncounted: number;
        categories: { category: string; amount: number }[];
    };
    top: TopProduct[];
    attention: Queue[];
    openShifts: OpenShift[];
    recent: { number: string; total: number; at: string; cashier: string }[];
    costing: (Costing & { baseline: Costing | null }) | null;
    stock: StockHealth | null;
    can: HomeCan;
    setup: SetupItem[];
    outlet: { id: number; name: string };
};

export type OperationalProps = {
    composition: 'operational';
    date: string;
    queues: Queue[];
    openShifts: OpenShift[];
    documents: {
        type: 'TB' | 'BK' | 'SO';
        number: string;
        date: string;
        at: string;
        supplier: string | null;
        reason: string | null;
    }[];
    can: HomeCan;
    setup: SetupItem[];
    outlet: { id: number; name: string };
};

export const PERIOD_LABEL: Record<PeriodKey, string> = {
    today: 'Hari ini',
    yesterday: 'Kemarin',
    '7d': '7 hari',
    '30d': '30 hari',
    this_month: 'Bulan ini',
    last_month: 'Bulan lalu',
    this_quarter: 'Kuartal ini',
    this_year: 'Tahun ini',
    last_year: 'Tahun lalu',
    custom: 'Rentang tanggal',
};
export const BASELINE_LABEL: Record<PeriodKey, string> = {
    today: 'kemarin',
    yesterday: 'hari sebelumnya',
    '7d': '7 hari sebelumnya',
    '30d': '30 hari sebelumnya',
    this_month: 'bulan lalu',
    last_month: 'bulan sebelumnya',
    this_quarter: 'kuartal lalu',
    this_year: 'tahun lalu',
    last_year: 'tahun sebelumnya',
    custom: 'periode sebelumnya',
};

/** The Beranda context line for a period other than today: "7 hari terakhir · …", "Bulan ini · …". */
export function periodHeading(key: PeriodKey, from: string, to: string): string {
    const label = key === '7d' || key === '30d' ? `${PERIOD_LABEL[key]} terakhir` : PERIOD_LABEL[key];
    return `${label} · ${periodText(from, to)}`;
}

/** Contract labels of the Beranda queues and attention items (HOME-ATTN-*, HOME-OPS-NOPHOTO). */
export function queueText(q: Queue): { before: string; n: number | null; after: string } {
    const prefix = q.outlet ? `${q.outlet}: ` : '';
    switch (q.id) {
        case 'HOME-ATTN-CASH':
            return { before: 'Selisih kas di ', n: q.count, after: ' shift' };
        case 'HOME-ATTN-VOIDS':
            return { before: '', n: q.count, after: ' transaksi dibatalkan' };
        case 'HOME-ATTN-LOW':
            return { before: prefix, n: q.count, after: ' produk stok menipis' };
        case 'HOME-ATTN-NEG':
            return { before: prefix, n: q.count, after: ' produk stok minus' };
        case 'HOME-ATTN-UNPRICED':
            return { before: '', n: q.count, after: ' produk belum ada harga jual' };
        case 'HOME-OPS-NOPHOTO':
            return { before: '', n: q.count, after: ' produk belum ada foto' };
        case 'HOME-ATTN-COUNT':
            return { before: 'Hitung stok menunggu posting', n: null, after: '' };
        case 'HOME-ATTN-NOPIN':
            return { before: '', n: q.count, after: ' penyetuju belum membuat PIN' };
        case 'HOME-ATTN-BACKUP':
            return { before: '', n: q.count, after: ' peringatan backup' };
        default:
            return { before: q.id, n: q.count, after: '' };
    }
}

const BACKUP_WARNINGS: Record<string, string> = {
    NO_KEY: 'Kunci backup belum diatur',
    BACKUP_FAILED: 'Backup terakhir gagal',
    BACKUP_OVERDUE: 'Belum ada backup terverifikasi dalam 26 jam',
    EXTERNAL_OVERDUE: 'Belum ada salinan di drive eksternal dalam 7 hari',
    DISK_HIGH: 'Ruang disk backup hampir penuh',
    WORKER_STALE: 'Pekerja backup di server tidak aktif',
};

/** Short Beranda text of a Backup & Pemulihan warning code (HOME-ATTN-BACKUP); the full text is on that page. */
export function backupWarningText(code: string): string {
    return BACKUP_WARNINGS[code] ?? code;
}

/** "+5,2%" / "-0,4%"; null when there is no baseline to compare with (or it is zero). */
export function percentChange(value: number, baseline: number | null): string | null {
    if (baseline === null || baseline === 0) return null;
    const pct = Math.round(((value - baseline) * 1000) / Math.abs(baseline)) / 10;
    return `${new Intl.NumberFormat('id-ID', { signDisplay: 'exceptZero', maximumFractionDigits: 1 }).format(pct)}%`;
}

/** "+3" / "-2" / "0" for a count difference. */
export function signedCount(value: number, baseline: number): string {
    const diff = value - baseline;
    return diff === 0 ? '0' : `${diff > 0 ? '+' : '-'}${new Intl.NumberFormat('id-ID').format(Math.abs(diff))}`;
}

/** "Rp 1,2 jt" for chart gridlines; display only. */
export function compactMoney(amount: number): string {
    const abs = Math.abs(amount);
    const sign = amount < 0 ? '-' : '';
    const nf = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 1 });
    if (abs >= 1_000_000_000) return `${sign}Rp ${nf.format(abs / 1_000_000_000)} M`;
    if (abs >= 1_000_000) return `${sign}Rp ${nf.format(abs / 1_000_000)} jt`;
    if (abs >= 1_000) return `${sign}Rp ${nf.format(abs / 1_000)} rb`;
    return formatMoney(amount).replace(/\s/g, ' ');
}

/** The next "nice" ceiling (1, 2 or 5 times a power of ten) so gridlines carry round values. */
export function niceCeil(value: number): number {
    if (value <= 0) return 1;
    const p = 10 ** Math.floor(Math.log10(value));
    const m = value / p;
    return (m <= 1 ? 1 : m <= 2 ? 2 : m <= 5 ? 5 : 10) * p;
}

const SHORT_MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];

/** "30 Nov" for an ISO date. */
export function shortDay(iso: string): string {
    const [, m, d] = iso.split('-').map(Number);
    return `${d} ${SHORT_MONTHS[m - 1]}`;
}

/** "05 Desember 2026" or "29 November 2026 – 05 Desember 2026". */
export function periodText(from: string, to: string): string {
    return from === to ? formatDate(from) : `${formatDate(from)} – ${formatDate(to)}`;
}

// ---------------------------------------------------------------------------------------------------
// Laporan periods (RPT-PERIOD). Dates are WIB calendar dates as ISO strings; arithmetic goes through UTC
// so the device time zone never shifts a date.

export const MAX_RANGE_DAYS = 366;

export type Preset = 'today' | 'yesterday' | '7d' | 'month' | 'lastMonth' | 'custom';

export const PRESET_LABEL: Record<Preset, string> = {
    today: 'Hari ini',
    yesterday: 'Kemarin',
    '7d': '7 hari terakhir',
    month: 'Bulan ini',
    lastMonth: 'Bulan lalu',
    custom: 'Pilih tanggal',
};

function parts(iso: string): [number, number, number] {
    const [y, m, d] = iso.split('-').map(Number);
    return [y, m, d];
}

function iso(date: Date): string {
    return date.toISOString().slice(0, 10);
}

export function addDays(date: string, days: number): string {
    const [y, m, d] = parts(date);
    return iso(new Date(Date.UTC(y, m - 1, d + days)));
}

/** Days from `from` to `to`, both included. */
export function inclusiveDays(from: string, to: string): number {
    const [fy, fm, fd] = parts(from);
    const [ty, tm, td] = parts(to);
    return Math.round((Date.UTC(ty, tm - 1, td) - Date.UTC(fy, fm - 1, fd)) / 86_400_000) + 1;
}

export function presetRange(preset: Exclude<Preset, 'custom'>, today: string): { from: string; to: string } {
    const [y, m] = parts(today);
    switch (preset) {
        case 'today':
            return { from: today, to: today };
        case 'yesterday':
            return { from: addDays(today, -1), to: addDays(today, -1) };
        case '7d':
            return { from: addDays(today, -6), to: today };
        case 'month':
            return { from: iso(new Date(Date.UTC(y, m - 1, 1))), to: iso(new Date(Date.UTC(y, m, 0))) };
        case 'lastMonth':
            return { from: iso(new Date(Date.UTC(y, m - 2, 1))), to: iso(new Date(Date.UTC(y, m - 1, 0))) };
    }
}

export function detectPreset(from: string, to: string, today: string): Preset {
    for (const p of ['today', 'yesterday', '7d', 'month', 'lastMonth'] as const) {
        const r = presetRange(p, today);
        if (r.from === from && r.to === to) return p;
    }
    return 'custom';
}

/** What a breakdown says about the shifts the blind count leaves out (BR-09); the CSV says the same. */
export function uncountedNote(shifts: number): string {
    return `Belum termasuk ${shifts} shift yang belum dihitung`;
}

export const REPORT_TAB_LABEL: Record<string, string> = {
    summary: 'Ringkasan',
    products: 'Produk',
    payments: 'Pembayaran',
    shifts: 'Kasir & shift',
    cash: 'Kas masuk/keluar',
    returns: 'Retur & batal',
    stock: 'Stok',
    profit: 'Laba kotor',
};

export const VOID_REASON_LABEL: Record<string, string> = {
    salah_input: 'Salah input',
    pelanggan_batal: 'Pelanggan batal',
    pembayaran_gagal: 'Pembayaran gagal',
    lainnya: 'Lainnya',
};

export const RETURN_REASON_LABEL: Record<string, string> = {
    rusak: 'Rusak',
    salah_barang: 'Salah barang',
    berubah_pikiran: 'Berubah pikiran',
    kedaluwarsa: 'Kedaluwarsa',
    lainnya: 'Lainnya',
};
