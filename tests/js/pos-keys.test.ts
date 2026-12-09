// POS-KEY-F9: a bare F9, once, with no dialog open.
import { describe, expect, it } from 'vitest';

import { isPayKey, POS_KEY_IDS } from '@/lib/pos-keys';

const press = (key: string, extra: Partial<Parameters<typeof isPayKey>[0]> = {}) => ({
    key,
    ctrlKey: false,
    metaKey: false,
    altKey: false,
    shiftKey: false,
    repeat: false,
    ...extra,
});

describe('pos keys', () => {
    it('F9 opens the payment dialog only when bare, not repeated and no dialog is open', () => {
        expect(isPayKey(press('F9'), false)).toBe(true);
        expect(isPayKey(press('F9'), true)).toBe(false);
        expect(isPayKey(press('F9', { repeat: true }), false)).toBe(false);
        expect(isPayKey(press('F9', { ctrlKey: true }), false)).toBe(false);
        expect(isPayKey(press('F9', { shiftKey: true }), false)).toBe(false);
        expect(isPayKey(press('F8'), false)).toBe(false);
    });

    it('carries the contract action ID', () => {
        expect(POS_KEY_IDS.pay.action).toBe('POS-KEY-F9');
    });
});
