// PF-PACK (CAP-09, BR-02): the rows of the pack section and what the product form sends.
import { describe, expect, it } from 'vitest';

import { blankPack, packPayload, packRows, packSummary, parseFactor } from '@/lib/packs';

describe('packs', () => {
    it('accepts only whole numbers greater than 1 as the size of a pack', () => {
        expect(parseFactor('12')).toBe(12);
        expect(parseFactor(' 2 ')).toBe(2);
        expect(parseFactor('1000000')).toBe(1_000_000);
        for (const bad of ['', '1', '0', '-3', '1,5', '1.5', 'abc', '1000001', '12345678']) {
            expect(parseFactor(bad), bad).toBeNull();
        }
    });

    it('sends trimmed names, numeric sizes and null for an empty barcode', () => {
        const rows = [
            { id: 4, name: ' Dus ', factor: '12', barcode: ' 899 ', used: true },
            { ...blankPack(), name: 'Lusin', factor: 'x' },
        ];
        expect(packPayload(rows)).toEqual([
            { id: 4, name: 'Dus', factor: 12, barcode: '899' },
            { id: null, name: 'Lusin', factor: 'x', barcode: null },
        ]);
    });

    it('builds rows from the saved packs and a summary once name and size are valid', () => {
        const [row] = packRows([{ id: 1, name: 'Dus', factor: 12, barcode: null, used: false }]);
        expect(row).toEqual({ id: 1, name: 'Dus', factor: '12', barcode: '', used: false });
        expect(packSummary(row, 'pcs')).toBe('1 Dus = 12 pcs');
        expect(packSummary({ ...row, factor: '1' }, 'pcs')).toBeNull();
        expect(packSummary({ ...row, name: ' ' }, 'pcs')).toBeNull();
    });
});
