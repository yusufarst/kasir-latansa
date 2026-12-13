import { describe, expect, it } from 'vitest';

import type { CatalogProduct } from '@/lib/catalog';
import {
    EMPTY_ISSUE,
    ISSUE_REASONS,
    issueHasContent,
    noteError,
    parseIssue,
    reasonLabel,
    receiptError,
    receiptNumber,
    serializeIssue,
    shortages,
} from '@/lib/issuing';
import type { ReceiveLine } from '@/lib/receiving';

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
    stockMilli: 20_000,
    photo: null,
    barcodes: [],
    packs: [{ id: 9, name: 'Dus', factorMilli: 12_000 }],
};

const line = (over: Partial<ReceiveLine> = {}): ReceiveLine => ({
    id: 'l1',
    productId: 3,
    packId: null,
    qty: '2',
    cost: null,
    ...over,
});

describe('issue reasons (BR-18)', () => {
    it('mirrors the seven server reasons with their labels', () => {
        expect(ISSUE_REASONS.map((r) => r.key)).toEqual([
            'dipakai',
            'rusak',
            'kedaluwarsa',
            'hilang',
            'sampel',
            'retur_pemasok',
            'lainnya',
        ]);
        expect(reasonLabel('dipakai')).toBe('Dipakai/produksi');
        expect(reasonLabel('sampel')).toBe('Sampel/promosi');
        expect(reasonLabel('nope')).toBeNull();
        expect(reasonLabel(null)).toBeNull();
    });

    it('asks for a note only with Lainnya', () => {
        expect(noteError({ reason: 'lainnya', note: '  ' })).toBe('Tulis alasan pengeluaran.');
        expect(noteError({ reason: 'lainnya', note: 'Tumpah' })).toBeNull();
        expect(noteError({ reason: 'rusak', note: '' })).toBeNull();
    });
});

describe('supplier return (KASIR-GAP-002)', () => {
    it('needs a receipt number and sends it only with Retur ke pemasok', () => {
        expect(receiptError({ reason: 'retur_pemasok', receipt: ' ' })).toBe(
            'Isi nomor penerimaan barang yang diretur.',
        );
        expect(receiptError({ reason: 'rusak', receipt: '' })).toBeNull();
        expect(receiptNumber({ reason: 'retur_pemasok', receipt: ' TB-LTS1-261212-0001 ' })).toBe(
            'TB-LTS1-261212-0001',
        );
        expect(receiptNumber({ reason: 'rusak', receipt: 'TB-LTS1-261212-0001' })).toBeNull();
        expect(reasonLabel('retur_pemasok')).toBe('Retur ke pemasok');
        expect(reasonLabel('batal_penerimaan')).toBe('Batal penerimaan');
        expect(reasonLabel(null)).toBeNull();
    });
});

describe('issue draft', () => {
    it('round-trips and survives malformed storage', () => {
        const draft = {
            reason: 'rusak',
            note: 'Basah',
            receipt: '',
            lines: [line()],
            uuid: '3b6f0e0e-0000-4000-8000-000000000001',
        };
        const supplier = { ...draft, reason: 'retur_pemasok', receipt: 'TB-LTS1-261212-0001' };
        expect(parseIssue(serializeIssue(supplier))).toEqual(supplier);
        // A draft stored before KASIR-GAP-002 has no receipt.
        expect(parseIssue(JSON.stringify({ v: 1, reason: 'rusak', note: '', lines: [], uuid: null })).receipt).toBe('');
        expect(parseIssue(serializeIssue(draft))).toEqual(draft);
        expect(parseIssue(null)).toEqual(EMPTY_ISSUE);
        expect(parseIssue('{broken')).toEqual(EMPTY_ISSUE);
        expect(parseIssue(JSON.stringify({ v: 2, lines: [] }))).toEqual(EMPTY_ISSUE);
        expect(parseIssue(JSON.stringify({ v: 1, reason: 'hack', lines: [{ id: 5 }] })).reason).toBe('');
    });

    it('has content with a line, a reason or a note', () => {
        expect(issueHasContent(EMPTY_ISSUE)).toBe(false);
        expect(issueHasContent({ ...EMPTY_ISSUE, reason: 'rusak' })).toBe(true);
        expect(issueHasContent({ ...EMPTY_ISSUE, note: ' x ' })).toBe(true);
        expect(issueHasContent({ ...EMPTY_ISSUE, receipt: 'TB-1' })).toBe(true);
        expect(issueHasContent({ ...EMPTY_ISSUE, lines: [line()] })).toBe(true);
    });
});

describe('BR-14 preview', () => {
    it('adds the base quantity of every line of a product, in packs too', () => {
        const byId = new Map([[3, pen]]);
        // 20 pcs on hand: 8 pcs + 1 Dus (12 pcs) is exactly 20, so nothing falls short.
        expect(shortages([line({ qty: '8' }), line({ id: 'l2', packId: 9, qty: '1' })], byId).size).toBe(0);
        // 9 pcs + 1 Dus is 21: the line is short and the available stock is shown.
        const short = shortages([line({ qty: '9' }), line({ id: 'l2', packId: 9, qty: '1' })], byId);
        expect(short.get(3)).toBe(20_000);
    });

    it('ignores invalid quantities and never reports a negative balance as available', () => {
        const byId = new Map([[3, { ...pen, stockMilli: -4000 }]]);
        expect(shortages([line({ qty: 'x' })], byId).size).toBe(0);
        expect(shortages([line({ qty: '1' })], byId).get(3)).toBe(0);
    });
});
