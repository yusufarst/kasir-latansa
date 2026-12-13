import { describe, expect, it } from 'vitest';

import { DEVICE_KEY, withPaperWidth } from '@/lib/device';

const storage = (value: unknown) => ({ getItem: (key: string) => (key === DEVICE_KEY ? JSON.stringify(value) : null) });

describe('withPaperWidth (KASIR-DEF-002)', () => {
    it('adds the device paper width to a print view URL', () => {
        expect(withPaperWidth('/sales/LTS1-261212-0001/receipt', storage({ paperWidth: 80 }))).toBe(
            '/sales/LTS1-261212-0001/receipt?width=80',
        );
        expect(withPaperWidth('/sales/LTS1-261212-0001/receipt?copy=1', storage({ paperWidth: 80 }))).toBe(
            '/sales/LTS1-261212-0001/receipt?copy=1&width=80',
        );
    });

    it('falls back to 58 mm without settings or with an unknown width', () => {
        expect(withPaperWidth('/shifts/7/print', null)).toBe('/shifts/7/print?width=58');
        expect(withPaperWidth('/returns/R-1/receipt', storage({ paperWidth: 72 }))).toBe(
            '/returns/R-1/receipt?width=58',
        );
        expect(withPaperWidth('/returns/R-1/receipt', { getItem: () => '{broken' })).toBe(
            '/returns/R-1/receipt?width=58',
        );
    });
});
