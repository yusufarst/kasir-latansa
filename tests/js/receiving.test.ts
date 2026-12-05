import { describe, expect, it } from 'vitest';

import type { CatalogProduct } from '@/lib/catalog';
import {
    addOne,
    baseMilli,
    costError,
    enteredMilli,
    lineValue,
    parseDraft,
    qtyError,
    type ReceiveLine,
    serializeDraft,
    toRequestLines,
} from '@/lib/receiving';

const pen: CatalogProduct = {
    id: 3,
    code: 'P000003',
    name: 'Pulpen gel hitam',
    categoryId: null,
    unit: 'pcs',
    allowsDecimal: false,
    price: 4500,
    sellable: true,
    trackStock: true,
    stockMilli: 0,
    photo: null,
    barcodes: [],
    packs: [{ id: 9, name: 'Dus', factorMilli: 12_000 }],
};
const tape: CatalogProduct = { ...pen, id: 10, unit: 'm', allowsDecimal: true, packs: [] };

const line = (over: Partial<ReceiveLine> = {}): ReceiveLine => ({
    id: 'l1',
    productId: 3,
    packId: null,
    qty: '2',
    cost: null,
    ...over,
});

describe('receiving lines', () => {
    it('converts a pack quantity to the base unit and values it per entered unit', () => {
        const l = line({ packId: 9, qty: '2', cost: 42_000 });
        expect(enteredMilli(l, pen)).toBe(2000);
        expect(baseMilli(l, pen)).toBe(24_000);
        expect(lineValue(l, pen)).toBe(84_000);
    });

    it('accepts decimals only for a decimal base unit, never for packs or whole units', () => {
        expect(enteredMilli(line({ productId: 10, qty: '1,25' }), tape)).toBe(1250);
        expect(enteredMilli(line({ qty: '1,5' }), pen)).toBeNull();
        expect(enteredMilli(line({ qty: '1.000' }), pen)).toBeNull();
        expect(qtyError(line({ qty: '1,5' }), pen)).toBe('Jumlah tidak valid.');
        expect(qtyError(line({ packId: 9, qty: '1,5' }), pen)).toBe('Jumlah tidak valid.');
        expect(qtyError(line({ qty: '0' }), pen)).toBe('Jumlah tidak valid.');
        expect(qtyError(line({ qty: '' }), pen)).toBe('Jumlah tidak valid.');
    });

    it('refuses a quantity beyond the server limit, also after the pack conversion', () => {
        expect(qtyError(line({ qty: '99999' }), pen)).toBeNull();
        expect(qtyError(line({ qty: '100000' }), pen)).toBe('Jumlah terlalu besar.');
        expect(qtyError(line({ packId: 9, qty: '8334' }), pen)).toBe('Jumlah terlalu besar.');
    });

    it('requires a cost only while costing is on, and allows zero', () => {
        expect(costError(line(), true)).toBe('Harga beli wajib diisi.');
        expect(costError(line(), false)).toBeNull();
        expect(costError(line({ cost: 0 }), true)).toBeNull();
        expect(costError(line({ cost: 1_000_000_000 }), true)).toBe('Harga beli tidak valid.');
    });

    it('adds one unit to the same product and pack, else appends a line', () => {
        let lines = addOne([], 3, null, 'a');
        lines = addOne(lines, 3, null, 'b');
        lines = addOne(lines, 3, 9, 'c');
        expect(lines.map((l) => [l.productId, l.packId, l.qty])).toEqual([
            [3, null, '2'],
            [3, 9, '1'],
        ]);
        expect(addOne([line({ productId: 10, qty: '1,5' })], 10, null, 'x')[0].qty).toBe('2,5');
    });

    it('builds request lines without empty optional fields', () => {
        const byId = new Map([
            [3, pen],
            [10, tape],
        ]);
        const body = toRequestLines(
            [line({ packId: 9, cost: 42_000 }), line({ id: 'l2', productId: 10, qty: '1,25' })],
            byId,
        );
        expect(body).toEqual([
            { product_id: 3, pack_id: 9, entered_qty_milli: 2000, unit_cost: 42_000 },
            { product_id: 10, entered_qty_milli: 1250 },
        ]);
    });
});

describe('receiving draft', () => {
    it('round-trips through storage and keeps the pending key', () => {
        const draft = { supplier: 'CV Contoh', reference: 'SJ-1', lines: [line({ cost: 5 })], uuid: 'u-1' };
        expect(parseDraft(serializeDraft(draft))).toEqual(draft);
    });

    it('turns anything malformed into an empty draft and drops bad lines', () => {
        expect(parseDraft(null).lines).toEqual([]);
        expect(parseDraft('{oops').lines).toEqual([]);
        expect(parseDraft(JSON.stringify({ v: 2, lines: [] })).lines).toEqual([]);
        const mixed = JSON.stringify({ v: 1, lines: [{ id: 'a', productId: 'x' }, line()], uuid: 5 });
        const parsed = parseDraft(mixed);
        expect(parsed.lines).toHaveLength(1);
        expect(parsed.uuid).toBeNull();
    });
});
