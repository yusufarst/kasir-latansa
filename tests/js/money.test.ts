// UT-MONEY-01 (browser half): lib/money.ts, lib/qty.ts and lib/format.ts give the same results as
// App\Support\Money and Qty for the shared vectors in tests/fixtures/money-vectors.json.
import { readFileSync } from 'node:fs';
import { describe, expect, it } from 'vitest';

import { formatMoney, formatQty } from '@/lib/format';
import { allocate, lineAmount, mulDiv, parseMoney, percent } from '@/lib/money';
import { parseQty } from '@/lib/qty';

type Vectors = {
    mulDiv: [number, number, number, number][];
    lineAmount: [number, number, number][];
    percent: [number, number, number][];
    allocate: [number, number[], number[]][];
    parseMoney: [string, number | null][];
    formatMoney: [number, string][];
    parseQty: [string, boolean, number | null][];
    formatQty: [number, string][];
};

const v = JSON.parse(readFileSync(new URL('../fixtures/money-vectors.json', import.meta.url), 'utf8')) as Vectors;

describe('UT-MONEY-01', () => {
    it.each(v.mulDiv)('mulDiv(%i, %i, %i) = %i', (a, b, c, expected) => {
        expect(mulDiv(a, b, c)).toBe(expected);
    });

    it('rejects division by zero', () => {
        expect(() => mulDiv(1, 1, 0)).toThrow();
    });

    it.each(v.lineAmount)('lineAmount(%i, %i) = %i', (qty, price, expected) => {
        expect(lineAmount(qty, price)).toBe(expected);
    });

    it.each(v.percent)('percent(%i, %i bp) = %i', (amount, bp, expected) => {
        expect(percent(amount, bp)).toBe(expected);
    });

    it.each(v.allocate)('allocate(%i, %j) = %j', (total, weights, expected) => {
        const parts = allocate(total, weights);
        expect(parts).toEqual(expected);
        expect(parts.reduce((s, p) => s + p, 0)).toBe(total);
    });

    it.each(v.parseMoney)('parseMoney(%j) = %j', (input, expected) => {
        expect(parseMoney(input)).toBe(expected);
    });

    it.each(v.formatMoney)('formatMoney(%i) = %j', (amount, expected) => {
        expect(formatMoney(amount)).toBe(expected);
    });

    it.each(v.parseQty)('parseQty(%j, decimal %j) = %j', (input, decimal, expected) => {
        expect(parseQty(input, decimal)).toBe(expected);
    });

    it.each(v.formatQty)('formatQty(%i) = %j', (milli, expected) => {
        expect(formatQty(milli)).toBe(expected);
    });
});
