// Browser photo shrink (COMMON-STANDARD §3.7): the long edge is capped at 2400 px, smaller photos keep their size.
import { describe, expect, it } from 'vitest';

import { PHOTO_MAX_EDGE, shrinkPhoto, targetSize } from '@/lib/photo';

describe('targetSize', () => {
    it('keeps photos within the limit unchanged', () => {
        expect(targetSize(800, 600)).toEqual({ width: 800, height: 600 });
        expect(targetSize(2400, 1800)).toEqual({ width: 2400, height: 1800 });
        expect(targetSize(1, 1)).toEqual({ width: 1, height: 1 });
    });

    it('caps a landscape long edge and keeps the ratio', () => {
        expect(targetSize(4800, 3600)).toEqual({ width: 2400, height: 1800 });
        expect(targetSize(4000, 3000)).toEqual({ width: 2400, height: 1800 });
    });

    it('caps a portrait long edge', () => {
        expect(targetSize(3000, 4000)).toEqual({ width: 1800, height: 2400 });
    });

    it('never yields a zero edge for extreme ratios', () => {
        const size = targetSize(24000, 3);
        expect(size.width).toBe(PHOTO_MAX_EDGE);
        expect(size.height).toBeGreaterThanOrEqual(1);
    });

    it('honours a custom maximum', () => {
        expect(targetSize(1000, 500, 400)).toEqual({ width: 400, height: 200 });
    });
});

describe('shrinkPhoto type check', () => {
    it('refuses a type outside JPG, PNG and WebP', async () => {
        const gif = new File([new Uint8Array(4)], 'a.gif', { type: 'image/gif' });
        await expect(shrinkPhoto(gif)).rejects.toThrow('Format foto harus JPG, PNG, atau WebP.');
    });
});
