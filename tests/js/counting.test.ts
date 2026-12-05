import { describe, expect, it } from 'vitest';

import type { CatalogProduct } from '@/lib/catalog';
import { addedValue, countedError, countedMilli, scanStep, signedQty, uncounted } from '@/lib/counting';

const pen: CatalogProduct = {
    id: 3,
    code: 'P000003',
    name: 'Pulpen gel hitam',
    categoryId: 1,
    unit: 'pcs',
    allowsDecimal: false,
    price: 4500,
    sellable: true,
    trackStock: true,
    stockMilli: 20_000,
    photo: null,
    barcodes: [],
    packs: [{ id: 9, name: 'Dus', factorMilli: 12_000 }],
};

describe('counted quantity (BR-02, BR-16)', () => {
    it('reads whole units as digits only and decimals up to three places', () => {
        expect(countedMilli('47', false)).toBe(47_000);
        expect(countedMilli('0', false)).toBe(0);
        expect(countedMilli('1,5', false)).toBeNull();
        expect(countedMilli('1.000', false)).toBeNull();
        expect(countedMilli('1,25', true)).toBe(1250);
        expect(countedMilli('-1', true)).toBeNull();
        expect(countedMilli('', true)).toBeNull();
        expect(countedMilli('abc', true)).toBeNull();
    });

    it('names the problem with the messages of the contract', () => {
        expect(countedError('', false)).toBe('Jumlah tidak valid.');
        expect(countedError('100000', false)).toBe('Jumlah terlalu besar.');
        expect(countedError('99999', false)).toBeNull();
        expect(countedError('0', false)).toBeNull();
    });
});

describe('scan steps', () => {
    it('adds one unit, or the factor of a pack barcode', () => {
        expect(scanStep(pen, null)).toBe(1000);
        expect(scanStep(pen, 9)).toBe(12_000);
        expect(scanStep(pen, 404)).toBe(1000);
        expect(addedValue('', false, 1000)).toBe('1');
        expect(addedValue('47', false, 12_000)).toBe('59');
        expect(addedValue('1,5', true, 1000)).toBe('2,5');
        expect(addedValue('99999', false, 12_000)).toBe('99999');
    });
});

describe('differences', () => {
    it('shows the sign', () => {
        expect(signedQty(2000)).toBe('+2');
        expect(signedQty(-1000)).toBe('-1');
        expect(signedQty(0)).toBe('0');
        expect(signedQty(1250)).toBe('+1,25');
    });
});

describe('uncounted list (COUNT-UNCOUNTED)', () => {
    const other = { ...pen, id: 4, name: 'Pensil 2B', categoryId: 2 };
    const supply = { ...pen, id: 5, name: 'Lakban', trackStock: false };

    it('lists tracked products in scope without a line, by name', () => {
        expect(uncounted([pen, other, supply], null, new Set()).map((p) => p.id)).toEqual([4, 3]);
        expect(uncounted([pen, other, supply], 1, new Set()).map((p) => p.id)).toEqual([3]);
        expect(uncounted([pen, other, supply], null, new Set([3])).map((p) => p.id)).toEqual([4]);
    });
});
