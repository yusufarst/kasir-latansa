// The Kasir cart: pure functions over lines of (product, quantity in thousandths) and its device draft
// (docs/04 RC-04, key `kasir.cart.v1.{user}.{outlet}`). Prices always come from the catalog at display time;
// the server recomputes everything at checkout (CS-06).

import { type CatalogProduct } from '@/lib/catalog';
import { type CartDiscount, parseDiscount } from '@/lib/discount';
import { lineAmount } from '@/lib/money';

export type CartLine = { productId: number; qtyMilli: number };

export const MAX_LINE_QTY_MILLI = 99_999_000;

export function cartKey(userId: number, outletId: number): string {
    return `kasir.cart.v1.${userId}.${outletId}`;
}

/** Adds to the line of that product (lines are per product in base units) or creates it at the end. */
export function addQty(lines: CartLine[], productId: number, qtyMilli: number): CartLine[] {
    const at = lines.findIndex((l) => l.productId === productId);
    if (at === -1) return [...lines, { productId, qtyMilli: Math.min(qtyMilli, MAX_LINE_QTY_MILLI) }];
    return lines.map((l, i) =>
        i === at ? { ...l, qtyMilli: Math.min(l.qtyMilli + qtyMilli, MAX_LINE_QTY_MILLI) } : l,
    );
}

export function setQty(lines: CartLine[], productId: number, qtyMilli: number): CartLine[] {
    return lines.map((l) =>
        l.productId === productId ? { ...l, qtyMilli: Math.min(qtyMilli, MAX_LINE_QTY_MILLI) } : l,
    );
}

export function removeLine(lines: CartLine[], productId: number): CartLine[] {
    return lines.filter((l) => l.productId !== productId);
}

/** Lines whose product the catalog knows, in cart order. */
export function resolve(
    lines: CartLine[],
    byId: Map<number, CatalogProduct>,
): { line: CartLine; product: CatalogProduct }[] {
    const out: { line: CartLine; product: CatalogProduct }[] = [];
    for (const line of lines) {
        const product = byId.get(line.productId);
        if (product) out.push({ line, product });
    }
    return out;
}

export function lineTotal(line: CartLine, product: CatalogProduct): number {
    return lineAmount(line.qtyMilli, product.price);
}

/** BR-03: the sum of the rounded line amounts (the subtotal; the discount of BR-04 comes off in lib/discount). */
export function cartTotal(lines: CartLine[], byId: Map<number, CatalogProduct>): number {
    return resolve(lines, byId).reduce((sum, { line, product }) => sum + lineTotal(line, product), 0);
}

/** "4 barang": whole units, with a started unit of a decimal item counting as one. */
export function itemCount(lines: CartLine[]): number {
    return lines.reduce((n, l) => n + Math.ceil(l.qtyMilli / 1000), 0);
}

/** BR-14: a tracked line above the available stock while the outlet blocks negative stock. */
export function stockShortage(line: CartLine, product: CatalogProduct, blocksNegative: boolean): number | null {
    if (!blocksNegative || !product.trackStock) return null;
    return line.qtyMilli > product.stockMilli ? Math.max(0, product.stockMilli) : null;
}

export type CheckoutLine = { product_id: number; qty_milli: number; expected_price: number };

export function toCheckoutLines(lines: CartLine[], byId: Map<number, CatalogProduct>): CheckoutLine[] {
    return resolve(lines, byId).map(({ line, product }) => ({
        product_id: product.id,
        qty_milli: line.qtyMilli,
        expected_price: product.price,
    }));
}

/** The device draft: the lines, the pending checkout key and the discount with its approval token (RC-04, CAP-22). */
export type CartDraft = { lines: CartLine[]; uuid: string | null; discount?: CartDiscount };

export function serializeDraft(draft: CartDraft): string {
    return JSON.stringify({
        v: 1,
        lines: draft.lines,
        uuid: draft.uuid,
        ...(draft.discount ? { discount: draft.discount } : {}),
    });
}

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

/** Reads a stored draft defensively: anything malformed is dropped rather than trusted. A discount needs lines to apply to. */
export function parseDraft(raw: string | null): CartDraft {
    const empty: CartDraft = { lines: [], uuid: null };
    if (!raw) return empty;
    try {
        const v = JSON.parse(raw) as { lines?: unknown; uuid?: unknown; discount?: unknown };
        const lines = Array.isArray(v.lines)
            ? v.lines.filter(
                  (l): l is CartLine =>
                      typeof l === 'object' &&
                      l !== null &&
                      Number.isSafeInteger((l as CartLine).productId) &&
                      Number.isSafeInteger((l as CartLine).qtyMilli) &&
                      (l as CartLine).qtyMilli > 0,
              )
            : [];
        const uuid = typeof v.uuid === 'string' && UUID.test(v.uuid) ? v.uuid : null;
        const discount = lines.length > 0 ? parseDiscount(v.discount) : null;
        return discount ? { lines, uuid, discount } : { lines, uuid };
    } catch {
        return empty;
    }
}
