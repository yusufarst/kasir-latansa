import { describe, expect, it } from 'vitest';

import { parseSaleNumber } from '@/lib/sale-number';

describe('sale-number pattern (IS-11, POS-OPEN-RECEIPT)', () => {
    it('reads the number with dashes, without dashes and in any case', () => {
        expect(parseSaleNumber('LTS1-261205-0007', 'LTS1')).toBe('LTS1-261205-0007');
        expect(parseSaleNumber('LTS12612050007', 'LTS1')).toBe('LTS1-261205-0007');
        expect(parseSaleNumber('lts1-2612050007', 'LTS1')).toBe('LTS1-261205-0007');
        expect(parseSaleNumber('LTS1261205-0007', 'lts1')).toBe('LTS1-261205-0007');
        expect(parseSaleNumber('  LTS1-261205-12345  ', 'LTS1')).toBe('LTS1-261205-12345');
    });

    it('is anchored on this outlet code', () => {
        expect(parseSaleNumber('LTS2-261205-0007', 'LTS1')).toBeNull();
        expect(parseSaleNumber('XLTS1-261205-0007', 'LTS1')).toBeNull();
        expect(parseSaleNumber('LTS1-261205-0007X', 'LTS1')).toBeNull();
        expect(parseSaleNumber('LTS1-261205-0007', '')).toBeNull();
    });

    it('needs a real month and day and at least four digits of sequence', () => {
        expect(parseSaleNumber('LTS1-261305-0007', 'LTS1')).toBeNull();
        expect(parseSaleNumber('LTS1-261200-0007', 'LTS1')).toBeNull();
        expect(parseSaleNumber('LTS1-261232-0007', 'LTS1')).toBeNull();
        expect(parseSaleNumber('LTS1-261205-007', 'LTS1')).toBeNull();
    });

    it('never takes an ordinary barcode for a receipt', () => {
        expect(parseSaleNumber('8991234500031', 'LTS1')).toBeNull();
        expect(parseSaleNumber('P000004', 'LTS1')).toBeNull();
        expect(parseSaleNumber('', 'LTS1')).toBeNull();
    });

    it('escapes regular-expression characters of the outlet code', () => {
        expect(parseSaleNumber('A.B-261205-0007', 'A.B')).toBe('A.B-261205-0007');
        expect(parseSaleNumber('AxB-261205-0007', 'A.B')).toBeNull();
    });
});
