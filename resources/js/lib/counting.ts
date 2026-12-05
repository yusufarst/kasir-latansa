// Pure helpers of the count sheet (SCR-COUNT, docs/04 W-11, BR-16): the counted quantity as typed, the +1 or
// +pack step of a scan, and the signed difference. Quantities are integer thousandths; a whole unit takes digits only.

import type { CatalogProduct } from '@/lib/catalog';
import { formatQty } from '@/lib/format';
import { parseQty, qtyToInput } from '@/lib/qty';

/** Mirrors App\Support\Stock\StockCount::MAX_QTY_MILLI. */
export const MAX_COUNT_MILLI = 99_999_000;

/** The counted quantity in thousandths; null when empty, negative or not valid for the unit (BR-02). */
export function countedMilli(value: string, allowsDecimal: boolean): number | null {
    const text = value.trim();
    if (text === '') return null;
    if (!allowsDecimal && !/^\d+$/.test(text)) return null;
    const milli = parseQty(text, allowsDecimal);
    return milli !== null && milli >= 0 ? milli : null;
}

export function countedError(value: string, allowsDecimal: boolean): string | null {
    const milli = countedMilli(value, allowsDecimal);
    if (milli === null) return 'Jumlah tidak valid.';
    if (milli > MAX_COUNT_MILLI) return 'Jumlah terlalu besar.';
    return null;
}

/** A scan adds one unit, or the factor of a pack barcode (docs/04 §9.1: "+ pack quantity"), to what is typed. */
export function addedValue(value: string, allowsDecimal: boolean, stepMilli: number): string {
    const current = countedMilli(value, allowsDecimal) ?? 0;
    return qtyToInput(Math.min(current + stepMilli, MAX_COUNT_MILLI));
}

/** The pack factor (thousandths of the base unit) a scanned barcode adds; 1 000 for a product barcode. */
export function scanStep(product: CatalogProduct, packId: number | null): number {
    return packId === null ? 1000 : (product.packs.find((k) => k.id === packId)?.factorMilli ?? 1000);
}

/** "+2", "-1", "0": the difference of a count line. */
export function signedQty(milli: number): string {
    return milli > 0 ? `+${formatQty(milli)}` : formatQty(milli);
}

/** Active tracked products of the count's scope without a line yet (COUNT-UNCOUNTED); no scope means all. */
export function uncounted(
    products: CatalogProduct[],
    categoryId: number | null,
    counted: ReadonlySet<number>,
): CatalogProduct[] {
    return products
        .filter((p) => p.trackStock && (categoryId === null || p.categoryId === categoryId) && !counted.has(p.id))
        .sort((a, b) => a.name.localeCompare(b.name, 'id'));
}
