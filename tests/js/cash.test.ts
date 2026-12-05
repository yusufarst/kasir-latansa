// UT-CASH-01 (docs/06 §3, docs/04 §9.9): quick-cash suggestions and denomination totals, plus the cart totals
// they feed (BR-03 line rounding).
import { describe, expect, it } from 'vitest';

import {
    addQty,
    cartTotal,
    itemCount,
    parseDraft,
    removeLine,
    serializeDraft,
    setQty,
    stockShortage,
    toCheckoutLines,
} from '@/lib/cart';
import type { CatalogProduct } from '@/lib/catalog';
import { DENOMINATIONS, denominationTotal, quickCash } from '@/lib/cash';

describe('UT-CASH-01 quick cash', () => {
    it('follows the documented examples', () => {
        expect(quickCash(125_000)).toEqual([130_000, 140_000, 150_000, 200_000]);
        expect(quickCash(26_500)).toEqual([30_000, 40_000, 50_000, 100_000]);
        expect(quickCash(3_000)).toEqual([5_000, 10_000, 20_000, 50_000]);
    });

    it('uses the smallest multiple strictly above the amount, even when it is already a multiple', () => {
        expect(quickCash(50_000)).toEqual([55_000, 60_000, 100_000]);
        expect(quickCash(100_000)).toEqual([105_000, 110_000, 120_000, 150_000]);
    });

    it('gives distinct ascending values and never more than four', () => {
        for (const due of [1, 999, 4_999, 5_000, 12_345, 99_999, 100_000, 987_654, 1_000_000]) {
            const chips = quickCash(due);
            expect(chips.length).toBeLessThanOrEqual(4);
            expect(new Set(chips).size).toBe(chips.length);
            expect([...chips].sort((a, b) => a - b)).toEqual(chips);
            expect(chips.every((c) => c > due)).toBe(true);
        }
    });

    it('handles zero and refuses nonsense', () => {
        expect(quickCash(0)).toEqual([5_000, 10_000, 20_000, 50_000]);
        expect(quickCash(-1)).toEqual([]);
        expect(quickCash(1.5)).toEqual([]);
    });
});

describe('UT-CASH-01 denominations', () => {
    it('lists the ten denominations largest first', () => {
        expect([...DENOMINATIONS]).toEqual([100_000, 50_000, 20_000, 10_000, 5_000, 2_000, 1_000, 500, 200, 100]);
    });

    it('sums counts and the free amount', () => {
        expect(denominationTotal({ 100_000: 8, 50_000: 6 })).toBe(1_100_000);
        expect(denominationTotal({ 100_000: 1, 500: 3, 100: 2 }, 1_250)).toBe(102_950);
        expect(denominationTotal({})).toBe(0);
        expect(denominationTotal({}, 12_500)).toBe(12_500);
    });
});

const product = (over: Partial<CatalogProduct>): CatalogProduct => ({
    id: 1,
    code: 'P1',
    name: 'Barang',
    categoryId: null,
    unit: 'pcs',
    allowsDecimal: false,
    price: 4_500,
    sellable: true,
    trackStock: true,
    stockMilli: 10_000,
    photo: null,
    barcodes: [],
    packs: [],
    ...over,
});

describe('UT-CASH-01 cart arithmetic', () => {
    const byId = new Map([
        [1, product({ id: 1, price: 4_500 })],
        [2, product({ id: 2, price: 9_500, stockMilli: 2_000 })],
        [3, product({ id: 3, price: 2_500, unit: 'm', allowsDecimal: true })],
    ]);

    it('adds per product, keeps line order and sums rounded line amounts', () => {
        let lines = addQty([], 1, 1000);
        lines = addQty(lines, 2, 1000);
        lines = addQty(lines, 1, 2000);
        expect(lines).toEqual([
            { productId: 1, qtyMilli: 3000 },
            { productId: 2, qtyMilli: 1000 },
        ]);
        expect(cartTotal(lines, byId)).toBe(13_500 + 9_500);
        expect(itemCount(lines)).toBe(4);
    });

    it('rounds decimal quantities half up per line (BR-03)', () => {
        const lines = addQty([], 3, 1250);
        expect(cartTotal(lines, byId)).toBe(3_125);
        expect(cartTotal(addQty([], 3, 1001), byId)).toBe(2_503);
        expect(itemCount(lines)).toBe(2);
    });

    it('sets and removes lines', () => {
        const lines = setQty(addQty(addQty([], 1, 1000), 2, 1000), 1, 5000);
        expect(lines[0].qtyMilli).toBe(5000);
        expect(removeLine(lines, 1)).toEqual([{ productId: 2, qtyMilli: 1000 }]);
    });

    it('flags a tracked line above the available stock', () => {
        expect(stockShortage({ productId: 2, qtyMilli: 3000 }, byId.get(2)!, true)).toBe(2000);
        expect(stockShortage({ productId: 2, qtyMilli: 2000 }, byId.get(2)!, true)).toBeNull();
        expect(stockShortage({ productId: 2, qtyMilli: 3000 }, byId.get(2)!, false)).toBeNull();
        expect(stockShortage({ productId: 1, qtyMilli: 11_000 }, product({ trackStock: false }), true)).toBeNull();
    });

    it('builds the checkout lines with the prices shown', () => {
        expect(toCheckoutLines(addQty([], 2, 2000), byId)).toEqual([
            { product_id: 2, qty_milli: 2000, expected_price: 9_500 },
        ]);
    });

    it('round-trips the device draft and drops malformed input', () => {
        const uuid = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';
        const draft = { lines: [{ productId: 1, qtyMilli: 2000 }], uuid };
        expect(parseDraft(serializeDraft(draft))).toEqual(draft);
        expect(parseDraft('not json')).toEqual({ lines: [], uuid: null });
        expect(parseDraft(null)).toEqual({ lines: [], uuid: null });
        expect(
            parseDraft(
                JSON.stringify({
                    lines: [
                        { productId: 'x', qtyMilli: 1 },
                        { productId: 1, qtyMilli: 0 },
                    ],
                    uuid: 'nope',
                }),
            ),
        ).toEqual({
            lines: [],
            uuid: null,
        });
    });
});
