// POS-MULTIPLIER (IS-10): what typed text means and what a pending multiplier does to an add.
import { describe, expect, it } from 'vitest';

import { applyMultiplier, readTypedMultiplier } from '@/lib/multiplier';

describe('typed multiplier', () => {
    it('reads n* as a multiplier, with decimals left for the add to judge', () => {
        expect(readTypedMultiplier('5*')).toEqual({ kind: 'set', milli: 5000 });
        expect(readTypedMultiplier(' 12* ')).toEqual({ kind: 'set', milli: 12_000 });
        expect(readTypedMultiplier('1,5*')).toEqual({ kind: 'set', milli: 1500 });
        expect(readTypedMultiplier('9999*')).toEqual({ kind: 'set', milli: 9_999_000 });
    });

    it('flags digits with a star that are out of range, and ignores everything else', () => {
        for (const bad of ['0*', '10000*', '1,2345*', '1,5,5*'])
            expect(readTypedMultiplier(bad), bad).toEqual({ kind: 'invalid' });
        for (const other of ['', '5', '*', 'abc*', '8991234500031', 'pulpen', '5*5']) {
            expect(readTypedMultiplier(other), other).toEqual({ kind: 'none' });
        }
    });
});

describe('applying the multiplier', () => {
    it('leaves a plain add alone', () => {
        expect(applyMultiplier(1000, null, false)).toEqual({ ok: true, qtyMilli: 1000 });
    });

    it('multiplies one unit or a pack factor exactly', () => {
        expect(applyMultiplier(1000, 5000, false)).toEqual({ ok: true, qtyMilli: 5000 });
        expect(applyMultiplier(12_000, 3000, false)).toEqual({ ok: true, qtyMilli: 36_000 });
        expect(applyMultiplier(1000, 1500, true)).toEqual({ ok: true, qtyMilli: 1500 });
        expect(applyMultiplier(12_000, 1500, true)).toEqual({ ok: true, qtyMilli: 18_000 });
    });

    it('refuses decimals for a unit that does not allow them', () => {
        expect(applyMultiplier(1000, 1500, false)).toEqual({ ok: false });
        expect(applyMultiplier(12_000, 2250, false)).toEqual({ ok: false });
    });
});
