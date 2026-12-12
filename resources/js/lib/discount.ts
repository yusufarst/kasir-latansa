// The transaction discount of BR-04 (CAP-22) on the Kasir screen: exact integer arithmetic that mirrors
// App\Support\Sales\Checkout. Display and validation only; the server recomputes the amount and the allocation.
//
// A discount is either a whole-rupiah amount or a percentage with up to two decimals. The percentage is held as
// basis points (percent × 100: 12,5 % = 1250), so it stays an exact integer end to end and feeds money.percent.

import { formatMoney } from '@/lib/format';
import { MAX_MONEY, percent } from '@/lib/money';

export type DiscountType = 'amount' | 'percent';

/** The cart's discount as the cashier chose it, with the approval that backs it for a Kasir (device draft, RC-04). */
export type CartDiscount = {
    type: DiscountType;
    /** Rupiah for `amount`, basis points for `percent`. */
    value: number;
    /** The single-use token of approvals.store; null for a holder of pos.discount or when it must be asked again. */
    token: string | null;
    /** Who approved, for "Diskon (disetujui {nama})". */
    approver: string | null;
    /** The signature of the cart the token was given for: the token is dropped once the cart differs (GAP-004). */
    bound?: string | null;
};

export const MAX_PERCENT_BP = 10_000;
export const MAX_DISCOUNT_VALUE = MAX_MONEY;

export const DISCOUNT_ERRORS = {
    percentFormat: 'Persen paling banyak 100 dengan 2 desimal.',
    tooLow: 'Diskon harus lebih dari Rp0.',
    tooHigh: 'Diskon melebihi subtotal.',
    wholeTotal: 'Diskon tidak boleh menghabiskan seluruh total.',
} as const;

/** "12,5" or "12.5" → 1250 basis points; up to three whole digits and two decimals; null when it is not a percentage. */
export function parsePercent(input: string): number | null {
    const m = /^(\d{1,3})(?:[.,](\d{1,2}))?$/.exec(input.trim());
    if (!m) return null;
    return Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0') || '0');
}

/** Basis points → an editable field value: 1250 → "12,5", 1000 → "10", 3333 → "33,33", 5 → "0,05". */
export function percentToInput(bp: number): string {
    const fraction = String(bp % 100)
        .padStart(2, '0')
        .replace(/0+$/, '');
    return `${Math.floor(bp / 100)}${fraction ? `,${fraction}` : ''}`;
}

/** "10 %" style label of a percentage discount for the summary. */
export function percentLabel(bp: number): string {
    return `${percentToInput(bp)}%`;
}

/** BR-04: `round(subtotal × percent ÷ 100)` for a percentage, the value itself for an amount. */
export function discountAmount(subtotal: number, type: DiscountType, value: number): number {
    return type === 'percent' ? percent(subtotal, value) : value;
}

export type DiscountCheck =
    | { ok: true; amount: number; total: number }
    /** `error` is null while nothing has been entered yet. */
    | { ok: false; error: string | null };

/**
 * The rules the server applies, in its order: above Rp 0, never above the subtotal (a percentage above 100 is above it
 * too), and a sale keeps a total above Rp 0 because its payments must add up to it (BR-07).
 */
export function checkDiscount(subtotal: number, type: DiscountType, value: number | null): DiscountCheck {
    if (value === null) return { ok: false, error: null };
    if (!Number.isSafeInteger(value) || value < 1) return { ok: false, error: DISCOUNT_ERRORS.tooLow };
    if (value > (type === 'percent' ? MAX_PERCENT_BP : MAX_DISCOUNT_VALUE))
        return { ok: false, error: DISCOUNT_ERRORS.tooHigh };
    const amount = discountAmount(subtotal, type, value);
    if (amount > subtotal) return { ok: false, error: DISCOUNT_ERRORS.tooHigh };
    if (amount < 1) return { ok: false, error: DISCOUNT_ERRORS.tooLow };
    if (amount === subtotal) return { ok: false, error: DISCOUNT_ERRORS.wholeTotal };
    return { ok: true, amount, total: subtotal - amount };
}

/** What a typed value means: amounts come from the money field, percentages from text; null while empty or malformed. */
export function resolveInput(type: DiscountType, amountValue: number | null, percentText: string): number | null {
    if (type === 'amount') return amountValue;
    return parsePercent(percentText);
}

/** The validation of the dialog's fields: a malformed percentage says so, an empty field says nothing. */
export function checkInput(
    subtotal: number,
    type: DiscountType,
    amountValue: number | null,
    percentText: string,
): DiscountCheck {
    if (type === 'percent' && percentText.trim() !== '' && parsePercent(percentText) === null)
        return { ok: false, error: DISCOUNT_ERRORS.percentFormat };
    return checkDiscount(subtotal, type, resolveInput(type, amountValue, percentText));
}

/** The cart changed under an applied discount (lines removed): the reason it no longer holds, or null while it does. */
export function discountProblem(subtotal: number, discount: CartDiscount | null): string | null {
    if (discount === null) return null;
    const check = checkDiscount(subtotal, discount.type, discount.value);
    return check.ok ? null : (check.error ?? DISCOUNT_ERRORS.tooLow);
}

/** The cart's total after its discount; the subtotal itself while no discount applies or it is invalid. */
export function netTotal(subtotal: number, discount: CartDiscount | null): number {
    if (discount === null) return subtotal;
    const check = checkDiscount(subtotal, discount.type, discount.value);
    return check.ok ? check.total : subtotal;
}

/** The discount amount of the summary line; 0 while no discount applies or it is invalid. */
export function discountOf(subtotal: number, discount: CartDiscount | null): number {
    if (discount === null) return 0;
    const check = checkDiscount(subtotal, discount.type, discount.value);
    return check.ok ? check.amount : 0;
}

/** The discount part of the checkout body: type and value only (the amount is the server's), and the token of a Kasir's approval. */
export function toCheckoutDiscount(discount: CartDiscount | null): {
    discount?: { type: DiscountType; value: number };
    approval_token?: string;
} {
    if (discount === null) return {};
    return {
        discount: { type: discount.type, value: discount.value },
        ...(discount.token ? { approval_token: discount.token } : {}),
    };
}

/** A checkout line as the approval binds it: the product, its quantity and the price the cart shows. */
export type BoundLine = { product_id: number; qty_milli: number; expected_price: number };

/**
 * Binds of the pos.discount approval (permissions.json): the type, the value and the cart it is given for (the lines
 * of the checkout body), so the approval backs exactly this discount on exactly this cart.
 */
export function approvalBinds(
    discount: Pick<CartDiscount, 'type' | 'value'>,
    lines: BoundLine[],
): { discount_type: DiscountType; discount_value: number; lines: BoundLine[] } {
    return {
        discount_type: discount.type,
        discount_value: discount.value,
        lines: lines.map((l) => ({
            product_id: l.product_id,
            qty_milli: l.qty_milli,
            expected_price: l.expected_price,
        })),
    };
}

/** What the approver of a discount reads (SCR-APPROVAL): the discount, its amount and the cart's totals. */
export function approvalSummary(
    discount: Pick<CartDiscount, 'type' | 'value'>,
    subtotal: number,
    lineCount: number,
): { rows: { label: string; value: string }[] } {
    const amount = discountAmount(subtotal, discount.type, discount.value);
    return {
        rows: [
            {
                label: 'Diskon',
                value:
                    discount.type === 'percent'
                        ? `${percentLabel(discount.value)} = ${formatMoney(amount)}`
                        : formatMoney(amount),
            },
            { label: 'Subtotal', value: `${formatMoney(subtotal)} (${lineCount} baris)` },
            { label: 'Total setelah diskon', value: formatMoney(Math.max(0, subtotal - amount)) },
        ],
    };
}

/** Reads a stored discount defensively: anything malformed is dropped rather than trusted. */
export function parseDiscount(raw: unknown): CartDiscount | null {
    if (typeof raw !== 'object' || raw === null) return null;
    const d = raw as Partial<Record<keyof CartDiscount, unknown>>;
    if (d.type !== 'amount' && d.type !== 'percent') return null;
    if (!Number.isSafeInteger(d.value) || (d.value as number) < 1 || (d.value as number) > MAX_DISCOUNT_VALUE)
        return null;
    return {
        type: d.type,
        value: d.value as number,
        token: typeof d.token === 'string' && d.token !== '' && d.token.length <= 128 ? d.token : null,
        approver: typeof d.approver === 'string' && d.approver !== '' ? d.approver.slice(0, 120) : null,
        ...(typeof d.bound === 'string' && d.bound.length <= 200_000 ? { bound: d.bound } : {}),
    };
}
