// The backup recovery code of docs/09 §6.2 (SCR-BACKUP-KEY): 120 random bits written as six groups of four
// base32 letters. It is made here, in the browser, shown once and sent once; the server keeps only the public
// key derived from it. Nothing in this file stores or logs the code.

const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

export const CODE_BYTES = 15;
export const GROUPS = 6;
export const GROUP_LENGTH = 4;

/** Random bytes source; the browser's CSPRNG by default, replaceable in tests. */
export type RandomBytes = (length: number) => Uint8Array;

export const browserRandom: RandomBytes = (length) => crypto.getRandomValues(new Uint8Array(length));

/** 15 bytes → `XXXX-XXXX-XXXX-XXXX-XXXX-XXXX`, the same encoding as App\Support\Backup\BackupKey::generateCode(). */
export function encodeCode(bytes: Uint8Array): string {
    if (bytes.length !== CODE_BYTES) throw new Error(`A recovery code needs ${CODE_BYTES} bytes.`);
    let bits = 0;
    let value = 0;
    let out = '';
    for (const byte of bytes) {
        value = (value << 8) | byte;
        bits += 8;
        while (bits >= 5) {
            out += ALPHABET[(value >>> (bits - 5)) & 31];
            bits -= 5;
        }
        value &= (1 << bits) - 1;
    }
    return groups(out).join('-');
}

export function generateCode(random: RandomBytes = browserRandom): string {
    return encodeCode(random(CODE_BYTES));
}

/** The six groups of a code, in order. */
export function groups(code: string): string[] {
    const plain = code.replace(/-/g, '');
    return Array.from({ length: plain.length / GROUP_LENGTH }, (_, i) =>
        plain.slice(i * GROUP_LENGTH, (i + 1) * GROUP_LENGTH),
    );
}

/** What the owner typed, read like the server reads it: capitals, no separators, look-alike digits mapped back. */
export function normalizeGroup(text: string): string {
    return text
        .replace(/[\s\-_.]/g, '')
        .toUpperCase()
        .replace(/0/g, 'O')
        .replace(/1/g, 'I')
        .replace(/8/g, 'B');
}

/** Three different group positions (1 to 6) to retype, in ascending order. */
export function pickPositions(random: RandomBytes = browserRandom): number[] {
    const pool = Array.from({ length: GROUPS }, (_, i) => i + 1);
    const picked: number[] = [];
    while (picked.length < 3) {
        // Rejection sampling keeps every remaining position equally likely.
        const limit = 256 - (256 % pool.length);
        let r = random(1)[0];
        while (r >= limit) r = random(1)[0];
        picked.push(pool.splice(r % pool.length, 1)[0]);
    }
    return picked.sort((a, b) => a - b);
}

/** Whether the retyped text is the group at that position (1-based). */
export function groupMatches(code: string, position: number, typed: string): boolean {
    const want = groups(code)[position - 1];
    return want !== undefined && normalizeGroup(typed) === want;
}

export type Retyped = { position: number; text: string };

/** The request body part for the three retyped groups. */
export function retypedBody(positions: number[], typed: Record<number, string>): Retyped[] {
    return positions.map((position) => ({ position, text: (typed[position] ?? '').trim() }));
}
