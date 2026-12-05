// UT-SCAN-01 (docs/06 §3): lib/scanner.ts vectors for IS-05, IS-06, IS-10, IS-15, IS-17 and IS-18, plus the
// exact-lookup and search rules of lib/catalog.ts (IS-07, IS-13, IS-14).
import { describe, expect, it } from 'vitest';

import { buildIndex, type CatalogProduct, lookupCode, searchProducts, unsellableReason } from '@/lib/catalog';
import {
    classifyTarget,
    clampGap,
    COMMIT_GUARD_MS,
    DoubleReadFilter,
    normalizeCode,
    parseMultiplier,
    ScanDetector,
} from '@/lib/scanner';

/** Feeds `text` one character per `gap` ms from `start`; returns the time of the last character. */
function feed(d: ScanDetector, text: string, start: number, gap: number): number {
    let t = start;
    for (const ch of text) {
        d.char(ch, t);
        t += gap;
    }
    return t - gap;
}

describe('UT-SCAN-01 burst detection (IS-05)', () => {
    it('treats ≥ 4 characters at ≤ 35 ms gaps ended by Enter as a scan', () => {
        const d = new ScanDetector();
        const last = feed(d, '8991234500017', 1000, 8);
        expect(d.isBurst()).toBe(true);
        expect(d.enter(last + 8)).toEqual({ kind: 'scan', scan: { code: '8991234500017', via: 'enter' } });
    });

    it('accepts gaps right at the threshold and rejects one millisecond above it', () => {
        const ok = new ScanDetector();
        feed(ok, 'ABCD', 0, 35);
        expect(ok.isBurst()).toBe(true);

        const slow = new ScanDetector();
        feed(slow, 'ABCD', 0, 36);
        expect(slow.isBurst()).toBe(false);
    });

    it('needs at least four characters', () => {
        const d = new ScanDetector();
        const last = feed(d, 'ABC', 0, 5);
        expect(d.isBurst()).toBe(false);
        expect(d.enter(last + 5)).toEqual({ kind: 'pass' });
    });

    it('treats human typing (≥ 80 ms gaps) as typing and lets Enter through', () => {
        const d = new ScanDetector();
        const last = feed(d, 'pulpen', 0, 80);
        expect(d.isBurst()).toBe(false);
        expect(d.enter(last + 90)).toEqual({ kind: 'pass' });
    });

    it('starts a new run after a pause so earlier typing is not part of the scan', () => {
        const d = new ScanDetector();
        feed(d, 'ab', 0, 90);
        feed(d, '12345678', 1000, 6);
        expect(d.pending()).toBe('12345678');
        expect(d.silence(1200)?.code).toBe('12345678');
    });

    it('adjusts the gap between 20 and 80 ms', () => {
        const d = new ScanDetector();
        d.setGap(70);
        feed(d, 'ABCDE', 0, 60);
        expect(d.isBurst()).toBe(true);
        expect(clampGap(5)).toBe(20);
        expect(clampGap(500)).toBe(80);
        expect(clampGap(Number.NaN)).toBe(35);
    });

    it('ends a scan after 100 ms of silence without Enter (Enter is the only suffix, silence the fallback)', () => {
        const d = new ScanDetector();
        const last = feed(d, '12345678', 0, 10);
        expect(d.silence(last + 100)).toEqual({ code: '12345678', via: 'silence' });
        expect(d.pending()).toBe('');
    });

    it('drops a short run when the silence timer fires', () => {
        const d = new ScanDetector();
        const last = feed(d, 'ab', 0, 10);
        expect(d.silence(last + 100)).toBeNull();
        expect(d.pending()).toBe('');
    });

    it('suppresses an Enter that arrives right after a scan ended (CS-02), then lets Enter through again', () => {
        const d = new ScanDetector();
        const last = feed(d, '12345678', 0, 10);
        d.silence(last + 100);
        expect(d.enter(last + 130)).toEqual({ kind: 'suppress' });
        expect(d.enter(last + 100 + COMMIT_GUARD_MS + 1)).toEqual({ kind: 'pass' });
    });

    it('reports a scan in progress or just ended so commit controls can ignore Enter and Space (CS-01)', () => {
        const d = new ScanDetector();
        expect(d.isRecent(0)).toBe(false);
        const last = feed(d, '12345678', 0, 10);
        expect(d.isRecent(last + 50)).toBe(true);
        d.enter(last + 20);
        expect(d.isRecent(last + 20 + 400)).toBe(true);
        expect(d.isRecent(last + 20 + 600)).toBe(false);
    });

    it('an Enter that comes too late after the burst is not part of it', () => {
        const d = new ScanDetector();
        const last = feed(d, '12345678', 0, 10);
        expect(d.enter(last + 400)).toEqual({ kind: 'pass' });
    });
});

describe('UT-SCAN-01 double reads (IS-18)', () => {
    it('ignores the same code within 250 ms and counts later repeats as intended', () => {
        const f = new DoubleReadFilter();
        expect(f.accept('123456', 0)).toBe(true);
        expect(f.accept('123456', 249)).toBe(false);
        expect(f.accept('123456', 700)).toBe(true);
        expect(f.accept('999999', 701)).toBe(true);
        expect(f.accept('123456', 702)).toBe(true);
    });
});

describe('UT-SCAN-01 normalization (IS-06)', () => {
    it('trims whitespace and control characters at both ends only', () => {
        expect(normalizeCode('  8991234500017\r\n')).toEqual({ ok: true, code: '8991234500017' });
        expect(normalizeCode('\u0002AB 12\u0003')).toEqual({ ok: true, code: 'AB 12' });
    });

    it('keeps case and leading zeros', () => {
        expect(normalizeCode('0012345678905')).toEqual({ ok: true, code: '0012345678905' });
        expect(normalizeCode('ABC123')).toEqual({ ok: true, code: 'ABC123' });
        expect(normalizeCode('abc123')).toEqual({ ok: true, code: 'abc123' });
    });

    it('refuses more than 64 characters and GS1 separators, never stripping them', () => {
        expect(normalizeCode('1'.repeat(64)).ok).toBe(true);
        expect(normalizeCode('1'.repeat(65))).toEqual({
            ok: false,
            error: 'Kode terlalu panjang (maks. 64 karakter).',
        });
        expect(normalizeCode('01\u001d1234')).toEqual({
            ok: false,
            error: 'Kode GS1 belum didukung. Scan barcode lain atau ketik kodenya.',
        });
    });

    it('treats blank input as nothing to look up', () => {
        expect(normalizeCode('  \r\n')).toEqual({ ok: false, error: '' });
    });
});

describe('UT-SCAN-01 multiplier (IS-10)', () => {
    it('reads "12*" as twelve', () => {
        expect(parseMultiplier('12*')).toBe(12_000);
        expect(parseMultiplier('1*')).toBe(1000);
        expect(parseMultiplier('9999*')).toBe(9_999_000);
    });

    it('allows decimals only for decimal units and rejects 0, 10000 and text', () => {
        expect(parseMultiplier('1,5*')).toBeNull();
        expect(parseMultiplier('1,5*', true)).toBe(1500);
        expect(parseMultiplier('2.25*', true)).toBe(2250);
        expect(parseMultiplier('0*')).toBeNull();
        expect(parseMultiplier('10000*')).toBeNull();
        expect(parseMultiplier('abc*')).toBeNull();
        expect(parseMultiplier('12')).toBeNull();
    });
});

describe('UT-SCAN-01 routing (IS-15, IS-17)', () => {
    it('sends a burst to the scan field, restores other inputs and routes everything else', () => {
        expect(classifyTarget({ tagName: 'INPUT', dataset: { scanField: '' } as unknown as DOMStringMap })).toBe(
            'scan-field',
        );
        expect(classifyTarget({ tagName: 'INPUT', dataset: {} as DOMStringMap })).toBe('other-input');
        expect(classifyTarget({ tagName: 'TEXTAREA' })).toBe('other-input');
        expect(classifyTarget({ tagName: 'BUTTON' })).toBe('outside');
        expect(classifyTarget({ tagName: 'BODY' })).toBe('outside');
        expect(classifyTarget(null)).toBe('outside');
    });
});

const product = (over: Partial<CatalogProduct>): CatalogProduct => ({
    id: 1,
    code: 'P000001',
    name: 'Barang',
    categoryId: null,
    unit: 'pcs',
    allowsDecimal: false,
    price: 1000,
    sellable: true,
    trackStock: true,
    stockMilli: 10_000,
    photo: null,
    barcodes: [],
    packs: [],
    ...over,
});

describe('UT-SCAN-01 lookup (IS-07, BR-19) and search (IS-13, IS-14)', () => {
    const products = [
        product({ id: 1, code: 'P000001', name: 'Pulpen gel', barcodes: [{ code: '0012345678905', packId: null }] }),
        product({
            id: 2,
            code: 'P000002',
            name: 'Kertas',
            barcodes: [
                { code: '8990000000001', packId: null },
                { code: '8990000000024', packId: 7 },
            ],
            packs: [{ id: 7, name: 'Dus', factorMilli: 24_000 }],
        }),
        product({ id: 3, code: 'P000003', name: 'Case A', barcodes: [{ code: 'abc123', packId: null }] }),
        product({ id: 4, code: 'P000004', name: 'Case B', barcodes: [{ code: 'ABC123', packId: null }] }),
        product({ id: 5, code: 'P000005', name: 'Tanpa harga', price: 0 }),
        product({ id: 6, code: 'P000006', name: 'Alat toko', sellable: false }),
    ];
    const index = buildIndex(products);

    it('finds the exact barcode first, keeping the leading zero', () => {
        expect(lookupCode(index, '0012345678905')?.product.id).toBe(1);
        expect(lookupCode(index, '12345678905')).toBeNull();
    });

    it('is case-sensitive for barcodes and case-insensitive for product codes', () => {
        expect(lookupCode(index, 'abc123')?.product.id).toBe(3);
        expect(lookupCode(index, 'ABC123')?.product.id).toBe(4);
        expect(lookupCode(index, 'p000002')).toMatchObject({ match: 'code', product: { id: 2 } });
    });

    it('maps a pack barcode to its pack', () => {
        expect(lookupCode(index, '8990000000024')).toMatchObject({
            match: 'barcode',
            pack: { name: 'Dus', factorMilli: 24_000 },
        });
        expect(lookupCode(index, '8990000000001')?.pack).toBeNull();
    });

    it('never selects a close match', () => {
        expect(lookupCode(index, '899000000000')).toBeNull();
        expect(lookupCode(index, 'Pulpen')).toBeNull();
    });

    it('explains why a product cannot be added (IS-12)', () => {
        expect(unsellableReason(products[4])).toBe('Tanpa harga belum punya harga jual.');
        expect(unsellableReason(products[5])).toBe('Alat toko bukan barang jual.');
        expect(unsellableReason(products[0])).toBeNull();
    });

    it('searches name contains or code starts with, from two characters, sellable first', () => {
        expect(searchProducts(products, 'p')).toEqual([]);
        expect(searchProducts(products, 'case').map((p) => p.id)).toEqual([3, 4]);
        expect(searchProducts(products, 'P00000').length).toBe(6);
        expect(
            searchProducts(products, 'P00000')
                .slice(-2)
                .map((p) => p.id),
        ).toEqual([6, 5]);
        expect(searchProducts(products, 'ertas').map((p) => p.id)).toEqual([2]);
    });

    it('returns at most 20 results', () => {
        const many = Array.from({ length: 30 }, (_, i) => product({ id: i + 1, code: `X${i}`, name: `Map ${i}` }));
        expect(searchProducts(many, 'map').length).toBe(20);
    });
});
