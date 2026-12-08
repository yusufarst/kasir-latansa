// Incremental SHA-256 (FIPS 180-4) for the external-copy check (docs/09 §7). WebCrypto only hashes a whole
// buffer at once, and a backup package can be several gigabytes, so the written file is read back in
// chunks and fed to this hasher without ever being held in memory.

const K = new Uint32Array([
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5, 0xd807aa98,
    0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786,
    0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da, 0x983e5152, 0xa831c66d, 0xb00327c8,
    0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967, 0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13,
    0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819,
    0xd6990624, 0xf40e3585, 0x106aa070, 0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a,
    0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7,
    0xc67178f2,
]);

const INITIAL = [0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19];

export class Sha256 {
    private readonly h = new Uint32Array(INITIAL);
    private readonly block = new Uint8Array(64);
    private readonly w = new Uint32Array(64);
    private used = 0;
    private total = 0;
    private done = false;

    /** Feeds bytes; may be called any number of times with chunks of any size. */
    update(data: Uint8Array): this {
        if (this.done) throw new Error('The hash is already finished.');
        this.total += data.length;
        let i = 0;
        if (this.used > 0) {
            const take = Math.min(64 - this.used, data.length);
            this.block.set(data.subarray(0, take), this.used);
            this.used += take;
            i = take;
            if (this.used < 64) return this;
            this.compress(this.block, 0);
            this.used = 0;
        }
        for (; i + 64 <= data.length; i += 64) this.compress(data, i);
        if (i < data.length) {
            this.block.set(data.subarray(i), 0);
            this.used = data.length - i;
        }
        return this;
    }

    /** The digest as 64 lowercase hex characters; the hasher cannot be used afterwards. */
    hex(): string {
        if (!this.done) this.finish();
        return Array.from(this.h, (word) => word.toString(16).padStart(8, '0')).join('');
    }

    private finish(): void {
        this.done = true;
        // Length in bits as a 64-bit big-endian number, computed without leaving the exact range of a double.
        const high = Math.floor(this.total / 0x20000000);
        const low = (this.total % 0x20000000) * 8;
        const pad = new Uint8Array(this.used < 56 ? 64 : 128);
        pad.set(this.block.subarray(0, this.used), 0);
        pad[this.used] = 0x80;
        const view = new DataView(pad.buffer);
        view.setUint32(pad.length - 8, high);
        view.setUint32(pad.length - 4, low);
        for (let o = 0; o < pad.length; o += 64) this.compress(pad, o);
    }

    private compress(p: Uint8Array, offset: number): void {
        const w = this.w;
        const h = this.h;
        let o = offset;
        for (let i = 0; i < 16; i++, o += 4) w[i] = (p[o] << 24) | (p[o + 1] << 16) | (p[o + 2] << 8) | p[o + 3];
        for (let i = 16; i < 64; i++) {
            const x = w[i - 15];
            const y = w[i - 2];
            const s0 = ((x >>> 7) | (x << 25)) ^ ((x >>> 18) | (x << 14)) ^ (x >>> 3);
            const s1 = ((y >>> 17) | (y << 15)) ^ ((y >>> 19) | (y << 13)) ^ (y >>> 10);
            w[i] = (w[i - 16] + s0 + w[i - 7] + s1) | 0;
        }
        let a = h[0];
        let b = h[1];
        let c = h[2];
        let d = h[3];
        let e = h[4];
        let f = h[5];
        let g = h[6];
        let hh = h[7];
        for (let i = 0; i < 64; i++) {
            const S1 = ((e >>> 6) | (e << 26)) ^ ((e >>> 11) | (e << 21)) ^ ((e >>> 25) | (e << 7));
            const ch = (e & f) ^ (~e & g);
            const t1 = (hh + S1 + ch + K[i] + w[i]) | 0;
            const S0 = ((a >>> 2) | (a << 30)) ^ ((a >>> 13) | (a << 19)) ^ ((a >>> 22) | (a << 10));
            const maj = (a & b) ^ (a & c) ^ (b & c);
            const t2 = (S0 + maj) | 0;
            hh = g;
            g = f;
            f = e;
            e = (d + t1) | 0;
            d = c;
            c = b;
            b = a;
            a = (t1 + t2) | 0;
        }
        h[0] += a;
        h[1] += b;
        h[2] += c;
        h[3] += d;
        h[4] += e;
        h[5] += f;
        h[6] += g;
        h[7] += hh;
    }
}

/**
 * Hashes a byte stream (a File's `stream()`) chunk by chunk and reports the bytes read so far. Aborting the
 * signal cancels the read.
 */
export async function sha256OfStream(
    stream: ReadableStream<Uint8Array>,
    onProgress?: (bytes: number) => void,
    signal?: AbortSignal,
): Promise<{ hex: string; size: number }> {
    const hash = new Sha256();
    const reader = stream.getReader();
    let size = 0;
    try {
        for (;;) {
            if (signal?.aborted) throw new DOMException('Aborted', 'AbortError');
            const { done, value } = await reader.read();
            if (done) break;
            hash.update(value);
            size += value.length;
            onProgress?.(size);
        }
    } catch (e) {
        await reader.cancel().catch(() => undefined);
        throw e;
    } finally {
        reader.releaseLock();
    }
    return { hex: hash.hex(), size };
}
