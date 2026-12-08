// The browser-side SHA-256 of the external-copy check (docs/09 §7): it must equal the server's hash for every
// length and every way the file is cut into chunks, because a wrong hash would mark a good copy as failed.
import { createHash, randomBytes } from 'node:crypto';
import { describe, expect, it } from 'vitest';

import { Sha256, sha256OfStream } from '@/lib/sha256';

const reference = (data: Uint8Array) => createHash('sha256').update(data).digest('hex');
const hashOf = (data: Uint8Array, cut: number[] = []) => {
    const h = new Sha256();
    let from = 0;
    for (const at of [...cut, data.length]) {
        h.update(data.subarray(from, at));
        from = at;
    }
    return h.hex();
};

describe('Sha256', () => {
    it('matches the standard test vectors', () => {
        const text = (s: string) => new TextEncoder().encode(s);
        expect(hashOf(text(''))).toBe('e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
        expect(hashOf(text('abc'))).toBe('ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
        expect(hashOf(text('abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq'))).toBe(
            '248d6a61d20638b8e5c026930c3e6039a33ce45964ff2167f6ecedd419db06c1',
        );
        expect(hashOf(new Uint8Array(1_000_000).fill(0x61))).toBe(
            'cdc76e5c9914fb9281a1c7e284d73e67f1809a48a497200e046d39ccc7112cd0',
        );
    });

    it('equals the reference for every length around the block and padding boundaries', () => {
        for (let length = 0; length <= 200; length++) {
            const data = randomBytes(length);
            expect(hashOf(data), `length ${length}`).toBe(reference(data));
        }
    });

    it('does not depend on how the input is cut into chunks', () => {
        const data = randomBytes(10_000);
        const expected = reference(data);
        expect(hashOf(data, [1, 63, 64, 65, 127, 128, 4096, 9999])).toBe(expected);
        expect(
            hashOf(
                data,
                Array.from({ length: 99 }, (_, i) => (i + 1) * 101),
            ),
        ).toBe(expected);
    });

    it('refuses more input after the digest', () => {
        const h = new Sha256();
        h.hex();
        expect(() => h.update(new Uint8Array(1))).toThrow();
    });
});

describe('sha256OfStream', () => {
    it('hashes a stream in chunks and reports the bytes read', async () => {
        const data = randomBytes(300_000);
        const file = new Blob([data]);
        const seen: number[] = [];
        const result = await sha256OfStream(file.stream() as ReadableStream<Uint8Array>, (n) => seen.push(n));
        expect(result).toEqual({ hex: reference(data), size: 300_000 });
        expect(seen.at(-1)).toBe(300_000);
        expect(seen).toEqual([...seen].sort((a, b) => a - b));
    });

    it('stops when aborted', async () => {
        const controller = new AbortController();
        controller.abort();
        await expect(
            sha256OfStream(
                new Blob([randomBytes(10)]).stream() as ReadableStream<Uint8Array>,
                undefined,
                controller.signal,
            ),
        ).rejects.toMatchObject({ name: 'AbortError' });
    });
});
