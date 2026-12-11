// Presentation formats of COMMON-STANDARD §5.5 and docs/04 §10.4. Times are always WIB (Asia/Jakarta);
// times are joined from formatToParts with a colon because id-ID alone writes 14.35.

const TZ = 'Asia/Jakarta';
const NBSP = ' ';

const groupFmt = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });

/** "Rp 12.500"; negatives "-Rp 5.000". */
export function formatMoney(amount: number): string {
    const sign = amount < 0 ? '-' : '';
    return `${sign}Rp${NBSP}${groupFmt.format(Math.abs(amount))}`;
}

/** Thousandths → "1,25", "48", "1.250" (no trailing zeros). */
export function formatQty(milli: number): string {
    const sign = milli < 0 ? '-' : '';
    const abs = Math.abs(milli);
    const whole = Math.floor(abs / 1000);
    const fraction = String(abs % 1000)
        .padStart(3, '0')
        .replace(/0+$/, '');
    return `${sign}${groupFmt.format(whole)}${fraction ? `,${fraction}` : ''}`;
}

/** "1,25 m", "48 pcs". */
export function formatQtyUnit(milli: number, unit: string): string {
    return `${formatQty(milli)}${NBSP}${unit}`;
}

type Parts = Record<'day' | 'month' | 'year' | 'hour' | 'minute' | 'second', string>;

const partsFmt = new Intl.DateTimeFormat('id-ID', {
    timeZone: TZ,
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23',
});

const MONTHS = [
    'Januari',
    'Februari',
    'Maret',
    'April',
    'Mei',
    'Juni',
    'Juli',
    'Agustus',
    'September',
    'Oktober',
    'November',
    'Desember',
];

function toDate(value: string | Date): Date {
    if (value instanceof Date) return value;
    // A plain ISO date (business date) is a WIB calendar date, not an instant.
    if (/^\d{4}-\d{2}-\d{2}$/.test(value)) return new Date(`${value}T00:00:00+07:00`);
    return new Date(value);
}

function parts(value: string | Date): Parts {
    const out = {} as Parts;
    for (const p of partsFmt.formatToParts(toDate(value))) {
        if (p.type in { day: 1, month: 1, year: 1, hour: 1, minute: 1, second: 1 }) {
            out[p.type as keyof Parts] = p.value;
        }
    }
    return out;
}

/** "08 September 2026". */
export function formatDate(value: string | Date): string {
    const p = parts(value);
    return `${p.day} ${MONTHS[Number(p.month) - 1]} ${p.year}`;
}

/** "Desember 2026" for "2026-12" (a monthly trend bucket). */
export function formatMonth(value: string): string {
    const [year, month] = value.split('-');
    return `${MONTHS[Number(month) - 1]} ${year}`;
}

/** "08-09-2026". */
export function formatDateCompact(value: string | Date): string {
    const p = parts(value);
    return `${p.day}-${p.month}-${p.year}`;
}

/** "14:35". */
export function formatTime(value: string | Date): string {
    const p = parts(value);
    return `${p.hour}:${p.minute}`;
}

/** "14:35:27". */
export function formatTimeSeconds(value: string | Date): string {
    const p = parts(value);
    return `${p.hour}:${p.minute}:${p.second}`;
}

/** "08 September 2026, 14:35 WIB"; with seconds for the audit log. */
export function formatDateTime(value: string | Date, seconds = false): string {
    const p = parts(value);
    return `${formatDate(value)}, ${p.hour}:${p.minute}${seconds ? `:${p.second}` : ''} WIB`;
}

/** "08-09-2026 14:35 WIB" for dense tables and receipts. */
export function formatDateTimeCompact(value: string | Date): string {
    const p = parts(value);
    return `${p.day}-${p.month}-${p.year} ${p.hour}:${p.minute} WIB`;
}

/** Today's WIB calendar date as ISO (YYYY-MM-DD). */
export function todayWib(now: Date = new Date()): string {
    const p = parts(now);
    return `${p.year}-${p.month}-${p.day}`;
}
