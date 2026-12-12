// The receiving draft of SCR-RECEIVE (docs/04 W-10, RC-04): pure functions over lines of (product, pack, entered quantity,
// cost per entered unit) and the device draft (key `kasir.draft.receive.v1.{user}.{outlet}`). Quantities are integer
// thousandths and money integer rupiah; the server recomputes base quantities, values and the number (CS-06).

import type { CatalogPack, CatalogProduct } from '@/lib/catalog';
import { MAX_MONEY, mulDiv } from '@/lib/money';
import { isWholeQty, parseQty, qtyToInput } from '@/lib/qty';

/** Mirrors App\Support\Stock\Receiving::MAX_QTY_MILLI and the unit cost bound of the store request. */
export const MAX_QTY_MILLI = 99_999_000;
export const MAX_UNIT_COST = MAX_MONEY;
export const MAX_LINES = 200;

export type ReceiveLine = {
    /** Local key only; never sent. */
    id: string;
    productId: number;
    packId: number | null;
    /** The quantity as typed ("2", "1,25"), in the line's unit. */
    qty: string;
    /** Cost per entered unit in whole rupiah; null while empty. */
    cost: number | null;
};

export type ReceiveDraft = {
    supplier: string;
    reference: string;
    lines: ReceiveLine[];
    /** The idempotency key kept while an outcome is unknown (RC-04). */
    uuid: string | null;
};

export const EMPTY_DRAFT: ReceiveDraft = { supplier: '', reference: '', lines: [], uuid: null };

export function draftKey(userId: number, outletId: number): string {
    return `kasir.draft.receive.v1.${userId}.${outletId}`;
}

export function serializeDraft(draft: ReceiveDraft): string {
    return JSON.stringify({ v: 1, ...draft });
}

/** Reads stored lines defensively (also used by the issue draft): a malformed line is dropped. */
export function parseLines(value: unknown): ReceiveLine[] {
    if (!Array.isArray(value)) return [];
    const lines: ReceiveLine[] = [];
    for (const l of value as Partial<ReceiveLine>[]) {
        if (!Number.isSafeInteger(l.productId) || typeof l.id !== 'string') continue;
        lines.push({
            id: l.id,
            productId: l.productId as number,
            packId: Number.isSafeInteger(l.packId) ? (l.packId as number) : null,
            qty: typeof l.qty === 'string' ? l.qty : '',
            cost: Number.isSafeInteger(l.cost) && (l.cost as number) >= 0 ? (l.cost as number) : null,
        });
    }
    return lines.slice(0, MAX_LINES);
}

/** Reads a stored draft defensively: anything malformed yields the empty draft or drops the bad line. */
export function parseDraft(raw: string | null): ReceiveDraft {
    if (!raw) return EMPTY_DRAFT;
    try {
        const v = JSON.parse(raw) as Partial<ReceiveDraft> & { v?: number };
        if (v.v !== 1 || !Array.isArray(v.lines)) return EMPTY_DRAFT;
        return {
            supplier: typeof v.supplier === 'string' ? v.supplier : '',
            reference: typeof v.reference === 'string' ? v.reference : '',
            lines: parseLines(v.lines),
            uuid: typeof v.uuid === 'string' ? v.uuid : null,
        };
    } catch {
        return EMPTY_DRAFT;
    }
}

export function hasContent(draft: ReceiveDraft): boolean {
    return draft.lines.length > 0 || draft.supplier.trim() !== '' || draft.reference.trim() !== '';
}

export function packOf(line: ReceiveLine, product: CatalogProduct): CatalogPack | null {
    return line.packId === null ? null : (product.packs.find((k) => k.id === line.packId) ?? null);
}

/** The unit of the line: the pack name or the product's base unit. */
export function unitName(line: ReceiveLine, product: CatalogProduct): string {
    return packOf(line, product)?.name ?? product.unit;
}

/** BR-02: packs are counted whole, and so is a base unit that does not allow decimals. */
export function allowsDecimalQty(line: ReceiveLine, product: CatalogProduct): boolean {
    return line.packId === null && product.allowsDecimal;
}

/** The entered quantity in thousandths of the line's unit; null when empty or not a valid positive number. */
export function enteredMilli(line: ReceiveLine, product: CatalogProduct): number | null {
    const decimal = allowsDecimalQty(line, product);
    // A whole unit takes digits only: "1.000" must never be read as one.
    if (!decimal && !/^\d+$/.test(line.qty.trim())) return null;
    const n = parseQty(line.qty, decimal);
    return n !== null && n > 0 ? n : null;
}

/** The quantity in the base unit: entered × pack factor (1 for the base unit). */
export function baseMilli(line: ReceiveLine, product: CatalogProduct): number | null {
    const entered = enteredMilli(line, product);
    if (entered === null) return null;
    return mulDiv(entered, packOf(line, product)?.factorMilli ?? 1000, 1000);
}

export function qtyError(line: ReceiveLine, product: CatalogProduct): string | null {
    const entered = enteredMilli(line, product);
    if (entered === null) return 'Jumlah tidak valid.';
    if (entered > MAX_QTY_MILLI) return 'Jumlah terlalu besar.';
    if (line.packId !== null && !isWholeQty(entered)) return 'Jumlah tidak valid.';
    const base = baseMilli(line, product);
    if (base === null || base > MAX_QTY_MILLI) return 'Jumlah terlalu besar.';
    return null;
}

/** BR-17: with costing on every line carries its cost per entered unit; zero is allowed. */
export function costError(line: ReceiveLine, costing: boolean): string | null {
    if (line.cost === null) return costing ? 'Harga beli wajib diisi.' : null;
    if (line.cost < 0 || line.cost > MAX_UNIT_COST) return 'Harga beli tidak valid.';
    return null;
}

/** Display value of a line: entered quantity × cost per entered unit (the server's own formula). */
export function lineValue(line: ReceiveLine, product: CatalogProduct): number | null {
    const entered = enteredMilli(line, product);
    if (entered === null || line.cost === null) return null;
    return mulDiv(entered, line.cost, 1000);
}

/** Adds one unit to the line of that product and pack, or appends a new line (RCV-SCAN). */
export function addOne(lines: ReceiveLine[], productId: number, packId: number | null, id: string): ReceiveLine[] {
    const at = lines.findIndex((l) => l.productId === productId && l.packId === packId);
    if (at === -1) return [...lines, { id, productId, packId, qty: '1', cost: null }];
    return lines.map((l, i) => {
        if (i !== at) return l;
        const current = parseQty(l.qty, true) ?? 0;
        return { ...l, qty: qtyToInput(Math.min(Math.max(current, 0) + 1000, MAX_QTY_MILLI)) };
    });
}

/** The request body lines; the caller checks every line first. */
export function toRequestLines(
    lines: ReceiveLine[],
    byId: Map<number, CatalogProduct>,
): { product_id: number; pack_id?: number; entered_qty_milli: number; unit_cost?: number }[] {
    return lines.map((l) => {
        const product = byId.get(l.productId) as CatalogProduct;
        return {
            product_id: l.productId,
            ...(l.packId !== null ? { pack_id: l.packId } : {}),
            entered_qty_milli: enteredMilli(l, product) as number,
            ...(l.cost !== null ? { unit_cost: l.cost } : {}),
        };
    });
}
