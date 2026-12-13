import { describe, expect, it } from 'vitest';

import { formatMoney, formatQtyUnit } from '@/lib/format';
import {
    approvalBinds,
    approvalSummary,
    attachBody,
    defaultQty,
    deltaText,
    isDirect,
    mapFields,
    newBody,
    packLabel,
    parseCounted,
    parseOpeningQty,
    priceBody,
    type QregForm,
    type QregUnit,
    submitLabel,
    successMessage,
    validateNew,
    validatePrice,
} from '@/lib/quick-register';

const pcs: QregUnit = { id: 1, code: 'pcs', name: 'Pieces', allowsDecimal: false };
const meter: QregUnit = { id: 2, code: 'm', name: 'Meter', allowsDecimal: true };
const form = (change: Partial<QregForm> = {}): QregForm => ({
    name: 'Kertas HVS A4',
    unitId: 1,
    categoryId: null,
    price: 52_000,
    qty: '5',
    ...change,
});
const can =
    (...granted: string[]) =>
    (expression: string) =>
        granted.includes(expression);

describe('opening quantity (BR-32)', () => {
    it('defaults to the multiplier or 1', () => {
        expect(defaultQty(null)).toBe('1');
        expect(defaultQty(0)).toBe('1');
        expect(defaultQty(12_000)).toBe('12');
        expect(defaultQty(2500)).toBe('2,5');
    });

    it('is at least 1, whole for whole-number units and at most 99.999', () => {
        expect(parseOpeningQty('5', false)).toBe(5000);
        expect(parseOpeningQty('1', false)).toBe(1000);
        expect(parseOpeningQty('0', false)).toBeNull();
        expect(parseOpeningQty('0,5', true)).toBeNull();
        expect(parseOpeningQty('2,5', true)).toBe(2500);
        expect(parseOpeningQty('2,5', false)).toBeNull();
        expect(parseOpeningQty('-1', false)).toBeNull();
        expect(parseOpeningQty('', false)).toBeNull();
        expect(parseOpeningQty('99999', false)).toBe(99_999_000);
        expect(parseOpeningQty('100000', false)).toBeNull();
    });
});

describe('who needs an approval (R6, mirrors QuickRegistration::direct)', () => {
    it('new: products.manage, and products.price when a price is given', () => {
        expect(isDirect(can('products.manage', 'products.price'), 'new', 5000)).toBe(true);
        expect(isDirect(can('products.manage'), 'new', 5000)).toBe(false);
        expect(isDirect(can('products.manage'), 'new', null)).toBe(true);
        expect(isDirect(can('products.manage'), 'new', 0)).toBe(true);
        expect(isDirect(can(), 'new', null)).toBe(false);
    });

    it('attach needs products.manage and price needs products.price', () => {
        expect(isDirect(can('products.manage'), 'attach', null)).toBe(true);
        expect(isDirect(can('products.price'), 'attach', null)).toBe(false);
        expect(isDirect(can('products.price'), 'price', 5000)).toBe(true);
        expect(isDirect(can('products.manage'), 'price', 5000)).toBe(false);
    });

    it('labels the button by mode, and a Kasir sees the approval note', () => {
        expect(submitLabel('new', true)).toBe('Simpan & tambahkan');
        expect(submitLabel('attach', true)).toBe('Tambahkan barcode');
        expect(submitLabel('price', true)).toBe('Simpan harga');
        expect(submitLabel('new', false)).toBe('Simpan (perlu persetujuan)');
        expect(submitLabel('price', false)).toBe('Simpan (perlu persetujuan)');
    });

    it('binds the approval to what each mode stores (GAP-010), null for what it ignores', () => {
        const none = {
            product_id: null,
            pack_id: null,
            name: null,
            unit_id: null,
            price: null,
            opening_qty_milli: null,
        };
        const unit = { id: 2, code: 'pcs', name: 'Pcs', allowsDecimal: false };
        const form = { name: ' Sabun ', unitId: 2, categoryId: null, price: 10_000, qty: '3' };
        expect(approvalBinds(newBody('899', 'pos', form, unit, null))).toEqual({
            ...none,
            mode: 'new',
            code: '899',
            name: 'Sabun',
            unit_id: 2,
            price: 10_000,
            opening_qty_milli: 3000,
        });
        expect(approvalBinds(attachBody('899', 'pos', 7, 4, 'tok'))).toEqual({
            ...none,
            mode: 'attach',
            code: '899',
            product_id: 7,
            pack_id: 4,
        });
        expect(approvalBinds(priceBody('P000011', 'pos', 11, 2_500, null))).toEqual({
            ...none,
            mode: 'price',
            code: 'P000011',
            product_id: 11,
            price: 2_500,
        });
        // Another price or quantity is another approval.
        const cheaper = approvalBinds(newBody('899', 'pos', { ...form, price: 100 }, unit, null));
        expect(cheaper.price).toBe(100);
        expect(approvalSummary(approvalBinds(newBody('899', 'pos', form, unit, null)), { unit }).rows).toEqual([
            { label: 'Barcode', value: '899' },
            { label: 'Nama', value: 'Sabun' },
            { label: 'Satuan', value: 'Pcs' },
            { label: 'Harga jual', value: formatMoney(10_000) },
            { label: 'Jumlah di toko', value: formatQtyUnit(3000, 'pcs') },
        ]);
    });
});

describe('QREG-NEW checks', () => {
    it('accepts a complete Kasir form', () => {
        expect(validateNew(form(), 'pos', pcs)).toEqual({});
    });

    it('needs a name of 1 to 120 characters and a unit', () => {
        expect(validateNew(form({ name: '   ' }), 'pos', pcs).name).toBe('Nama produk wajib diisi.');
        expect(validateNew(form({ name: 'x'.repeat(121) }), 'pos', pcs).name).toBe(
            'Nama produk maksimal 120 karakter.',
        );
        expect(validateNew(form({ name: 'x'.repeat(120) }), 'pos', pcs)).toEqual({});
        expect(validateNew(form(), 'pos', undefined).unit).toBe('Pilih satuan.');
    });

    it('on the Kasir screen needs a price above zero and Jumlah di toko sekarang of at least 1', () => {
        expect(validateNew(form({ price: null }), 'pos', pcs).price).toBe('Harga jual wajib diisi.');
        expect(validateNew(form({ price: 0 }), 'pos', pcs).price).toBe('Harga jual wajib diisi.');
        expect(validateNew(form({ qty: '0' }), 'pos', pcs).qty).toBe('Jumlah di toko minimal 1.');
        expect(validateNew(form({ qty: '' }), 'pos', pcs).qty).toBe('Jumlah di toko minimal 1.');
        expect(validateNew(form({ qty: '1,5' }), 'pos', pcs).qty).toBe('Jumlah tidak valid.');
        expect(validateNew(form({ qty: '1,5' }), 'pos', meter)).toEqual({});
    });

    it('from Terima and Hitung the price and the quantity are optional', () => {
        expect(validateNew(form({ price: null, qty: '' }), 'receive', pcs)).toEqual({});
        expect(validateNew(form({ price: null, qty: 'x' }), 'count', pcs)).toEqual({});
    });

    it('rejects a price above the limit on every screen', () => {
        // The money limit every screen shares (KASIR-DEF-009): what is saved here can be sold at the cashier.
        expect(validateNew(form({ price: 1_000_000_000 }), 'receive', pcs).price).toBe('Harga jual tidak valid.');
        expect(validateNew(form({ price: 999_999_999 }), 'receive', pcs).price).toBeUndefined();
    });
});

describe('QREG-PRICE checks', () => {
    it('needs an integer price above zero', () => {
        expect(validatePrice(null).price).toBe('Harga jual wajib diisi.');
        expect(validatePrice(0).price).toBe('Harga jual wajib diisi.');
        expect(validatePrice(1500)).toEqual({});
    });
});

describe('request bodies', () => {
    it('sends the opening quantity only from the Kasir screen, with the token when there is one', () => {
        expect(newBody('899', 'pos', form({ categoryId: 3 }), pcs, null)).toEqual({
            mode: 'new',
            context: 'pos',
            code: '899',
            name: 'Kertas HVS A4',
            unit_id: 1,
            category_id: 3,
            price: 52_000,
            opening_qty_milli: 5000,
        });
        const receive = newBody('899', 'receive', form({ price: null }), pcs, 'tok');
        expect(receive).toEqual({
            mode: 'new',
            context: 'receive',
            code: '899',
            name: 'Kertas HVS A4',
            unit_id: 1,
            category_id: null,
            price: null,
            approval_token: 'tok',
        });
        expect('opening_qty_milli' in receive).toBe(false);
    });

    it('trims the name', () => {
        expect(newBody('899', 'receive', form({ name: '  Spidol  ' }), pcs, null).name).toBe('Spidol');
    });

    it('builds the attach and price bodies', () => {
        expect(attachBody('899', 'pos', 7, null, null)).toEqual({
            mode: 'attach',
            context: 'pos',
            code: '899',
            product_id: 7,
            pack_id: null,
        });
        expect(attachBody('899', 'receive', 7, 9, 'tok')).toEqual({
            mode: 'attach',
            context: 'receive',
            code: '899',
            product_id: 7,
            pack_id: 9,
            approval_token: 'tok',
        });
        expect(priceBody('P000011', 'pos', 11, 8500, null)).toEqual({
            mode: 'price',
            context: 'pos',
            code: 'P000011',
            product_id: 11,
            price: 8500,
        });
    });
});

describe('server answers', () => {
    it('maps server field names to the dialog fields', () => {
        expect(
            mapFields({
                name: ['Nama produk wajib diisi.'],
                unit_id: 'Pilih satuan.',
                price: ['Harga jual tidak valid.'],
                opening_qty_milli: ['Jumlah tidak valid.'],
                product_id: ['Produk tidak ditemukan.'],
                pack_id: 'Kemasan tidak ditemukan.',
                code: 'Barcode sudah dipakai oleh Pulpen.',
                other: 'ignored',
            }),
        ).toEqual({
            name: 'Nama produk wajib diisi.',
            unit: 'Pilih satuan.',
            price: 'Harga jual tidak valid.',
            qty: 'Jumlah tidak valid.',
            product: 'Produk tidak ditemukan.',
            pack: 'Kemasan tidak ditemukan.',
            code: 'Barcode sudah dipakai oleh Pulpen.',
        });
        expect(mapFields(undefined)).toEqual({});
    });

    it('words the success toast by mode', () => {
        expect(successMessage('new')).toBe('Produk didaftarkan.');
        expect(successMessage('attach')).toBe('Barcode ditambahkan.');
        expect(successMessage('price')).toBe('Harga disimpan.');
    });

    it('labels a pack', () => {
        expect(packLabel('Dus', 12_000, 'pcs')).toBe('Dus (12 pcs)');
        expect(packLabel('Rol', 2500, 'm')).toBe('Rol (2,5 m)');
    });
});

describe('one-line correction (BR-16)', () => {
    it('counts 0 or more, whole for whole-number units, at most 99.999', () => {
        expect(parseCounted('0', false)).toBe(0);
        expect(parseCounted('7', false)).toBe(7000);
        expect(parseCounted('7,5', false)).toBeNull();
        expect(parseCounted('7,5', true)).toBe(7500);
        expect(parseCounted('-1', true)).toBeNull();
        expect(parseCounted('', false)).toBeNull();
        expect(parseCounted('abc', false)).toBeNull();
        expect(parseCounted('100000', false)).toBeNull();
    });

    it('words the change for the review step', () => {
        expect(deltaText(0, 'pcs')).toBe('tidak berubah');
        expect(deltaText(3000, 'pcs')).toBe('+3 pcs');
        expect(deltaText(-2500, 'm')).toBe('-2,5 m');
    });
});
