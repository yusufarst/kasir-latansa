// The recovery code made in the browser (docs/09 §6.2, BKP-KEY-SAVE) must be the one the server reads: the same
// base32 as App\Support\Backup\BackupKey::generateCode(), and the same reading of look-alike characters.
import { describe, expect, it } from 'vitest';

import {
    CODE_BYTES,
    encodeCode,
    generateCode,
    groupMatches,
    groups,
    normalizeGroup,
    pickPositions,
    retypedBody,
} from '@/lib/recovery-code';

const hex = (h: string) => Uint8Array.from(h.match(/../g)!.map((b) => parseInt(b, 16)));

describe('encodeCode', () => {
    it('encodes like the server does (vectors taken from BackupKey::base32)', () => {
        expect(encodeCode(hex('000000000000000000000000000000'))).toBe('AAAA-AAAA-AAAA-AAAA-AAAA-AAAA');
        expect(encodeCode(hex('ffffffffffffffffffffffffffffff'))).toBe('7777-7777-7777-7777-7777-7777');
        expect(encodeCode(hex('000102030405060708090a0b0c0d0e'))).toBe('AAAQ-EAYE-AUDA-OCAJ-BIFQ-YDIO');
        expect(encodeCode(hex('0123456789abcdef0123456789abcd'))).toBe('AERU-KZ4J-VPG6-6AJD-IVTY-TK6N');
        expect(encodeCode(hex('a1b2c3d4e5f60718293a4b5c6d7e8f'))).toBe('UGZM-HVHF-6YDR-QKJ2-JNOG-27UP');
    });

    it('needs exactly 15 bytes', () => {
        expect(() => encodeCode(new Uint8Array(14))).toThrow();
        expect(() => encodeCode(new Uint8Array(16))).toThrow();
    });

    it('makes a different well-formed code every time', () => {
        const seen = new Set(Array.from({ length: 50 }, () => generateCode()));
        expect(seen.size).toBe(50);
        for (const code of seen) expect(code).toMatch(/^([A-Z2-7]{4}-){5}[A-Z2-7]{4}$/);
        expect(CODE_BYTES * 8).toBe(120);
    });
});

describe('retyped groups', () => {
    const code = 'AERU-KZ4J-VPG6-6AJD-IVTY-TK6N';

    it('splits the code into its six groups', () => {
        expect(groups(code)).toEqual(['AERU', 'KZ4J', 'VPG6', '6AJD', 'IVTY', 'TK6N']);
    });

    it('reads what was typed the way the server does', () => {
        expect(normalizeGroup(' kz4j ')).toBe('KZ4J');
        expect(normalizeGroup('0-1_8.')).toBe('OIB');
        expect(groupMatches(code, 2, 'kz4j')).toBe(true);
        expect(groupMatches(code, 4, '6aj-d')).toBe(true);
        expect(groupMatches(code, 4, '6AJO')).toBe(false);
        expect(groupMatches(code, 2, '')).toBe(false);
        expect(groupMatches(code, 7, 'AERU')).toBe(false);
    });

    it('picks three different positions in ascending order', () => {
        for (let i = 0; i < 200; i++) {
            const picked = pickPositions();
            expect(picked).toHaveLength(3);
            expect(new Set(picked).size).toBe(3);
            expect([...picked].sort((a, b) => a - b)).toEqual(picked);
            expect(picked.every((p) => p >= 1 && p <= 6)).toBe(true);
        }
    });

    it('can pick every position', () => {
        const seen = new Set<number>();
        for (let i = 0; i < 300; i++) pickPositions().forEach((p) => seen.add(p));
        expect([...seen].sort()).toEqual([1, 2, 3, 4, 5, 6]);
    });

    it('builds the request part with trimmed text', () => {
        expect(retypedBody([2, 4, 5], { 2: ' kz4j ', 4: '6AJD' })).toEqual([
            { position: 2, text: 'kz4j' },
            { position: 4, text: '6AJD' },
            { position: 5, text: '' },
        ]);
    });
});
