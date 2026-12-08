// E2E-DEVICE-01 / IS-23 vectors: the scanner test box reports what the listener of IS-05 would decide.
import { describe, expect, it } from 'vitest';

import {
    IDLE_END_MS,
    MSG_READY,
    MSG_SUFFIX_NONE,
    MSG_TYPED,
    msgSuffixOther,
    ScanDiagnostics,
    type ScanReport,
} from '@/lib/scan-diagnostics';
import { saveDevice, loadDevice, DEVICE_KEY } from '@/lib/device';

function feedKeys(d: ScanDiagnostics, text: string, gap: number, start = 0): number {
    let at = start;
    for (const ch of text) {
        d.key(ch, at);
        at += gap;
    }
    return at;
}

describe('ScanDiagnostics', () => {
    it('reports a fast read ending with Enter as ready, with gaps and no suggestion needed', () => {
        const d = new ScanDiagnostics(35);
        const end = feedKeys(d, '8991234567890', 8);
        const r = d.key('Enter', end) as ScanReport;
        expect(r).toMatchObject({
            code: '8991234567890',
            length: 13,
            minGapMs: 8,
            maxGapMs: 8,
            suffix: 'Enter',
            verdict: 'ready',
            message: MSG_READY,
        });
        expect(r.suggestedGapMs).toBe(20);
    });

    it('names another suffix key and asks for Enter', () => {
        const d = new ScanDiagnostics(35);
        const end = feedKeys(d, '8991234567890', 6);
        const r = d.key('Tab', end) as ScanReport;
        expect(r.verdict).toBe('suffix-other');
        expect(r.message).toBe(msgSuffixOther('Tab'));
        expect(r.suffix).toBe('Tab');
    });

    it('reports a fast read without any suffix once the run goes idle', () => {
        const d = new ScanDiagnostics(35);
        feedKeys(d, 'ABC12345', 7);
        expect(d.pending()).toBe(true);
        const r = d.idle() as ScanReport;
        expect(r).toMatchObject({ suffix: null, verdict: 'suffix-none', message: MSG_SUFFIX_NONE });
        expect(d.pending()).toBe(false);
    });

    it('reports a read with a gap above the burst gap as typing and suggests a gap that would pass', () => {
        const d = new ScanDiagnostics(35);
        const end = feedKeys(d, '12345678', 50);
        const r = d.key('Enter', end) as ScanReport;
        expect(r).toMatchObject({ verdict: 'typed', message: MSG_TYPED, maxGapMs: 50, suggestedGapMs: 80 });
        const wider = new ScanDiagnostics(80);
        const e2 = feedKeys(wider, '12345678', 50);
        expect((wider.key('Enter', e2) as ScanReport).verdict).toBe('ready');
    });

    it('treats fewer than four characters as typing', () => {
        const d = new ScanDiagnostics(35);
        const end = feedKeys(d, '123', 5);
        expect((d.key('Enter', end) as ScanReport).verdict).toBe('typed');
    });

    it('finishes the earlier run when a character arrives after the idle end', () => {
        const d = new ScanDiagnostics(35);
        feedKeys(d, '11112222', 5);
        const earlier = d.key('9', 1000 + IDLE_END_MS);
        expect(earlier?.code).toBe('11112222');
        expect(d.pending()).toBe(true);
    });

    it('ignores modifier keys and does nothing on Enter without characters', () => {
        const d = new ScanDiagnostics(35);
        expect(d.key('Shift', 0)).toBeNull();
        expect(d.key('Enter', 10)).toBeNull();
        expect(d.pending()).toBe(false);
    });

    it('flags a repeat of the same code within 250 ms as a device double read', () => {
        const d = new ScanDiagnostics(35);
        const first = { code: 'X1' } as ScanReport;
        expect(d.isDoubleRead(first, 1000)).toBe(false);
        expect(d.isDoubleRead(first, 1100)).toBe(true);
        expect(d.isDoubleRead(first, 1500)).toBe(false);
        expect(d.isDoubleRead({ code: 'X2' } as ScanReport, 1550)).toBe(false);
    });
});

describe('saveDevice', () => {
    const memory = () => {
        const data = new Map<string, string>();
        return {
            getItem: (k: string) => data.get(k) ?? null,
            setItem: (k: string, v: string) => void data.set(k, v),
            data,
        };
    };

    it('merges changes, clamps the burst gap and keeps the other stored keys', () => {
        const store = memory();
        store.setItem(DEVICE_KEY, JSON.stringify({ sound: false, paperWidth: 80 }));
        const saved = saveDevice({ burstGapMs: 500, scannerAttached: true }, store);
        expect(saved).toMatchObject({ burstGapMs: 80, scannerAttached: true, sound: false, paperWidth: 80 });
        expect(loadDevice(store)).toEqual(saved);
    });

    it('survives a storage that refuses writes', () => {
        const saved = saveDevice(
            { paperWidth: 80 },
            {
                getItem: () => null,
                setItem: () => {
                    throw new Error('quota');
                },
            },
        );
        expect(saved.paperWidth).toBe(80);
    });
});
