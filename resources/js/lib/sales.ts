// After-sale helpers (BR-10, BR-11, BR-12): labels of the contract, and whole-rupiah display arithmetic that
// mirrors App\Support\Sales\SaleReturn. The server recomputes every amount; these figures are only shown beforehand.
import { mulDiv } from '@/lib/money';

export type SaleStatus = 'COMPLETED' | 'VOIDED';

export const SALE_STATUS_LABEL: Record<SaleStatus, string> = { COMPLETED: 'Selesai', VOIDED: 'Dibatalkan' };

/** Void reasons of SALE-VOID; keys match App\Support\Sales\SaleVoid::REASONS. */
export const VOID_REASONS = [
    { value: 'salah_input', label: 'Salah input' },
    { value: 'pelanggan_batal', label: 'Pelanggan batal' },
    { value: 'pembayaran_gagal', label: 'Pembayaran gagal' },
    { value: 'lainnya', label: 'Lainnya' },
] as const;

/** Return reasons of RET-SUBMIT; keys match App\Support\Sales\SaleReturn::REASONS. */
export const RETURN_REASONS = [
    { value: 'rusak', label: 'Rusak' },
    { value: 'salah_barang', label: 'Salah barang' },
    { value: 'berubah_pikiran', label: 'Pelanggan berubah pikiran' },
    { value: 'kedaluwarsa', label: 'Kedaluwarsa' },
    { value: 'lainnya', label: 'Lainnya' },
] as const;

export type VoidReason = (typeof VOID_REASONS)[number]['value'];
export type ReturnReason = (typeof RETURN_REASONS)[number]['value'];

export function voidReasonLabel(value: string | null): string {
    return VOID_REASONS.find((r) => r.value === value)?.label ?? value ?? '';
}

export function returnReasonLabel(value: string | null): string {
    return RETURN_REASONS.find((r) => r.value === value)?.label ?? value ?? '';
}

export type ReturnableLine = {
    qtyMilli: number;
    returnedMilli: number;
    /** Net amount of the sold line. */
    amount: number;
    /** What earlier returns already took of that amount. */
    returnedAmount: number;
    trackStock: boolean;
};

/** Quantity still returnable, in thousandths. */
export function returnableMilli(line: Pick<ReturnableLine, 'qtyMilli' | 'returnedMilli'>): number {
    return Math.max(0, line.qtyMilli - line.returnedMilli);
}

/**
 * BR-12: a partial return takes round(net amount × returned ÷ sold); the return that reaches the sold quantity takes
 * the exact remainder, so the parts always add up to the line. Integer arithmetic only.
 */
export function returnAmount(line: ReturnableLine, qtyMilli: number): number {
    if (qtyMilli <= 0) return 0;
    const left = returnableMilli(line);
    if (qtyMilli >= left) return line.amount - line.returnedAmount;
    return mulDiv(line.amount, qtyMilli, line.qtyMilli);
}

/** BR-11: a damaged item is not restocked by default; every other reason is. Untracked lines never restock. */
export function defaultRestock(reason: ReturnReason | null, trackStock: boolean): boolean {
    return trackStock && reason !== 'rusak';
}

/**
 * Validates an internal /sales/... path from ?return_to= after opening a shift (KASIR-F17-306),
 * rejecting external origins, protocol-relative URLs, or unexpected paths.
 */
export function safeSalesReturnPath(search: string): string | null {
    const raw = new URLSearchParams(search).get('return_to');
    if (!raw) return null;
    return /^\/sales\/[A-Za-z0-9_-]+(?:\/return)?$/.test(raw) ? raw : null;
}
