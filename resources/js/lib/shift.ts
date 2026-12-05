// Shift helpers (BR-08, BR-09, docs/04 §9.9): whole-rupiah arithmetic only, never floating point on money.

/** A shift opened more than this long ago gets the stale-shift warning on the Kasir screen (POS-STALE-*). */
export const STALE_AFTER_MS = 16 * 60 * 60 * 1000;

export function isStale(openedAt: string, now: number = Date.now()): boolean {
    const opened = Date.parse(openedAt);
    return Number.isFinite(opened) && now - opened > STALE_AFTER_MS;
}

/** Cash reasons of the contract (CASH-SUBMIT); keys match App\Support\Shifts\ShiftCash::REASONS. */
export const CASH_REASONS = [
    { value: 'tambah_modal', label: 'Tambah modal', direction: 'in' },
    { value: 'setor_owner', label: 'Setor ke Owner', direction: 'out' },
    { value: 'beli_keperluan', label: 'Beli keperluan toko', direction: 'out' },
    { value: 'lainnya', label: 'Lainnya', direction: 'both' },
] as const;

export type CashReason = (typeof CASH_REASONS)[number]['value'];
export type CashDirection = 'in' | 'out';

export function reasonLabel(value: string): string {
    return CASH_REASONS.find((r) => r.value === value)?.label ?? value;
}

export function reasonsFor(direction: CashDirection): (typeof CASH_REASONS)[number][] {
    return CASH_REASONS.filter((r) => r.direction === 'both' || r.direction === direction);
}

/** Total of a per-denomination count: Σ count × value, plus an "other" amount. Integer rupiah. */
export function denominationTotal(counts: Record<number, number>, other: number = 0): number {
    let sum = other;
    for (const [value, n] of Object.entries(counts)) sum += Number(value) * n;
    return sum;
}

/** Digits of an input as a non-negative integer, capped to `maxDigits`; null when empty. */
export function digitsToInt(text: string, maxDigits: number): number | null {
    const digits = text.replace(/\D/g, '').slice(0, maxDigits);
    return digits === '' ? null : Number(digits);
}

/** The cash dialog is hosted once in the shell; the chip menu and the close screen ask it to open. */
export const OPEN_CASH_EVENT = 'kasir:open-cash';

export function openCashMovement(direction: CashDirection): void {
    window.dispatchEvent(new CustomEvent<CashDirection>(OPEN_CASH_EVENT, { detail: direction }));
}

export const STATUS_LABEL: Record<'OPEN' | 'COUNTED' | 'CLOSED', string> = {
    OPEN: 'Berjalan',
    COUNTED: 'Menunggu tutup',
    CLOSED: 'Ditutup',
};

/** "Kurang Rp 5.000" / "Lebih Rp 5.000" / "Cocok" for a difference counted − expected. */
export function differenceWord(difference: number): 'Cocok' | 'Kurang' | 'Lebih' {
    return difference === 0 ? 'Cocok' : difference < 0 ? 'Kurang' : 'Lebih';
}

/** sessionStorage, or null when the browser blocks it ("hidden for this session"). */
export function sessionStore(): Storage | null {
    try {
        return typeof window === 'undefined' ? null : window.sessionStorage;
    } catch {
        return null;
    }
}
