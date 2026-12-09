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
    /** Null for the viewer's own open shift: the count is blind until it is counted (BR-09). */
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

export type PeriodKey = 'today' | '7d' | '30d';

export type ExecutiveProps = {
    composition: 'executive';
    period: { key: PeriodKey; from: string; to: string; baselineFrom: string; baselineTo: string };
    kpis: {
        net: { value: number; baseline: number | null };
        transactions: { value: number; baseline: number | null };
        average: { value: number; baseline: number | null };
        cash: { value: number; baseline: number | null; closed: number };
    };
    summary: Summary;
    trend: {
        unit: 'hour' | 'day';
        points: { label: string; value: number | null; baseline: number | null; final: boolean }[];
    };
    mix: {
        payments: { method: string; kind: string; amount: number }[];
        categories: { category: string; amount: number }[];
    };
    top: TopProduct[];
    attention: Queue[];
    openShifts: OpenShift[];
    recent: { number: string; total: number; at: string; cashier: string }[];
    costing: Costing | null;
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

export const PERIOD_LABEL: Record<PeriodKey, string> = { today: 'Hari ini', '7d': '7 hari', '30d': '30 hari' };
export const BASELINE_LABEL: Record<PeriodKey, string> = {
    today: 'kemarin',
    '7d': '7 hari sebelumnya',
    '30d': '30 hari sebelumnya',
};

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
        default:
            return { before: q.id, n: q.count, after: '' };
    }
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

export const REPORT_TAB_LABEL: Record<string, string> = {
    summary: 'Ringkasan',
    products: 'Produk',
    payments: 'Pembayaran',
    shifts: 'Kasir & shift',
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
