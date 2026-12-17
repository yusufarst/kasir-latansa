// UT-RET-01 (browser half): the return amounts shown before saving follow BR-12 (the server stays the authority).
import { describe, expect, it } from 'vitest';

import { defaultRestock, returnableMilli, returnAmount, type ReturnableLine, safeSalesReturnPath } from '@/lib/sales';

const line = (over: Partial<ReturnableLine> = {}): ReturnableLine => ({
    qtyMilli: 3000,
    returnedMilli: 0,
    amount: 6600,
    returnedAmount: 0,
    trackStock: true,
    ...over,
});

describe('returnAmount (BR-12)', () => {
    it('is proportional for a partial return, rounded half away from zero', () => {
        expect(returnAmount(line({ amount: 10_000 }), 1000)).toBe(3333);
        expect(returnAmount(line({ amount: 10_000 }), 2000)).toBe(6667);
        expect(returnAmount(line({ amount: 6600 }), 1000)).toBe(2200);
    });

    it('takes the exact remainder when the return reaches the sold quantity', () => {
        // 10.000 over 3: one piece 3.333, the other two take 6.667, so the parts add up to the line.
        const first = returnAmount(line({ amount: 10_000 }), 1000);
        const rest = returnAmount(line({ amount: 10_000, returnedMilli: 1000, returnedAmount: first }), 2000);
        expect(first + rest).toBe(10_000);
        expect(returnAmount(line({ amount: 10_000 }), 3000)).toBe(10_000);
    });

    it('is zero for no quantity and never uses floating point on decimal quantities', () => {
        expect(returnAmount(line(), 0)).toBe(0);
        expect(returnAmount(line({ qtyMilli: 2500, amount: 7500 }), 1250)).toBe(3750);
    });
});

describe('returnable quantity and restock default', () => {
    it('subtracts what was already returned', () => {
        expect(returnableMilli(line({ returnedMilli: 1000 }))).toBe(2000);
        expect(returnableMilli(line({ returnedMilli: 3000 }))).toBe(0);
    });

    it('restocks by default except for Rusak and untracked lines (BR-11)', () => {
        expect(defaultRestock('salah_barang', true)).toBe(true);
        expect(defaultRestock(null, true)).toBe(true);
        expect(defaultRestock('rusak', true)).toBe(false);
        expect(defaultRestock('salah_barang', false)).toBe(false);
    });
});

describe('safeSalesReturnPath (KASIR-F17-306)', () => {
    it('accepts valid internal sales and return paths only', () => {
        expect(safeSalesReturnPath('?return_to=%2Fsales%2FLTS1-261205-0001%2Freturn')).toBe(
            '/sales/LTS1-261205-0001/return',
        );
        expect(safeSalesReturnPath('?return_to=%2Fsales%2FLTS1-261205-0001')).toBe('/sales/LTS1-261205-0001');
    });

    it('rejects external URLs, protocol-relative paths, traversal, and non-sales routes', () => {
        for (const bad of [
            '',
            '?return_to=https://evil.example/sales/1',
            '?return_to=//evil.example/sales/1',
            '?return_to=/pos',
            '?return_to=/sales/..',
            '?return_to=/sales/.',
            '?return_to=/sales/foo/../admin',
            '?return_to=/sales/1/void',
        ]) {
            expect(safeSalesReturnPath(bad)).toBeNull();
        }
    });
});
