// The scanner test box of Perangkat ini (IS-23, COMMON-STANDARD §8): classifies one key stream like the
// real scan listener (IS-05) but only measures and reports. Pure and clock-injected; nothing is stored or sent.

import { BURST_MIN_CHARS, clampGap, DOUBLE_READ_MS } from '@/lib/scanner';

/** A run with no further key for this long is finished, so a scanner without a suffix still gets a report. */
export const IDLE_END_MS = 400;

export const MSG_READY = 'Scanner siap dipakai';
export const MSG_TYPED = 'Terbaca sebagai ketikan. Naikkan kecepatan scanner.';
export const MSG_SUFFIX_NONE = 'Akhiran tidak terdeteksi. Atur scanner ke akhiran Enter.';
export const msgSuffixOther = (key: string): string => `Akhiran ${key} terdeteksi. Atur scanner ke akhiran Enter.`;

export type ScanVerdict = 'ready' | 'typed' | 'suffix-none' | 'suffix-other';

export type ScanReport = {
    /** The characters read, without the suffix key. */
    code: string;
    length: number;
    /** Smallest and largest gap between two character keys in ms; null for a single character. */
    minGapMs: number | null;
    maxGapMs: number | null;
    /** "Enter", another key name such as "Tab", or null when no suffix key arrived. */
    suffix: string | null;
    /** How many device double reads (same code within 250 ms) were dropped after this read (IS-18). */
    duplicates: number;
    /** A burst gap that would have classified this read as a scan, within 20-80 ms; null when no key gaps were seen. */
    suggestedGapMs: number | null;
    verdict: ScanVerdict;
    message: string;
};

const IGNORED_KEYS = new Set([
    'Shift',
    'Control',
    'Alt',
    'Meta',
    'CapsLock',
    'AltGraph',
    'Dead',
    'Process',
    'Unidentified',
]);

export class ScanDiagnostics {
    private chars = '';
    private gaps: number[] = [];
    private lastAt = Number.NEGATIVE_INFINITY;
    private lastCode: string | null = null;
    private lastCodeAt = Number.NEGATIVE_INFINITY;

    constructor(private gapMs: number) {}

    setGap(ms: number): void {
        this.gapMs = clampGap(ms);
    }

    /** True while characters are waiting for a suffix or the idle end. */
    pending(): boolean {
        return this.chars !== '';
    }

    /**
     * One key press. Returns a report when it ends a run (a suffix key), a report for the earlier run when the
     * new character arrives after the idle end, or a duplicate marker through `duplicate()`.
     */
    key(key: string, at: number, mods: { ctrl?: boolean; alt?: boolean; meta?: boolean } = {}): ScanReport | null {
        if (IGNORED_KEYS.has(key)) return null;
        if (key.length === 1 && !(mods.ctrl || mods.alt || mods.meta)) {
            const earlier = this.chars !== '' && at - this.lastAt > IDLE_END_MS ? this.finish(null) : null;
            if (this.chars !== '') this.gaps.push(at - this.lastAt);
            this.chars += key;
            this.lastAt = at;
            return earlier;
        }
        if (this.chars === '') return null;
        return this.finish(key);
    }

    /** The idle timer fired: finishes the run without a suffix. */
    idle(): ScanReport | null {
        return this.chars === '' ? null : this.finish(null);
    }

    reset(): void {
        this.chars = '';
        this.gaps = [];
        this.lastAt = Number.NEGATIVE_INFINITY;
        this.lastCode = null;
    }

    /** A run that repeats the previous code within 250 ms is a device double read: dropped, counted on the first report. */
    isDoubleRead(report: ScanReport, at: number): boolean {
        const same = this.lastCode === report.code && at - this.lastCodeAt < DOUBLE_READ_MS;
        this.lastCode = report.code;
        this.lastCodeAt = at;
        return same;
    }

    private finish(suffix: string | null): ScanReport {
        const code = this.chars;
        const gaps = this.gaps;
        this.chars = '';
        this.gaps = [];
        const maxGap = gaps.length ? Math.max(...gaps) : null;
        const minGap = gaps.length ? Math.min(...gaps) : null;
        const burst = code.length >= BURST_MIN_CHARS && (maxGap === null || maxGap <= this.gapMs);
        let verdict: ScanVerdict;
        let message: string;
        if (!burst) {
            verdict = 'typed';
            message = MSG_TYPED;
        } else if (suffix === null) {
            verdict = 'suffix-none';
            message = MSG_SUFFIX_NONE;
        } else if (suffix !== 'Enter') {
            verdict = 'suffix-other';
            message = msgSuffixOther(suffix);
        } else {
            verdict = 'ready';
            message = MSG_READY;
        }

        return {
            code,
            length: code.length,
            minGapMs: minGap === null ? null : round(minGap),
            maxGapMs: maxGap === null ? null : round(maxGap),
            suffix,
            duplicates: 0,
            suggestedGapMs: maxGap === null ? null : clampGap(Math.ceil(maxGap * 2)),
            verdict,
            message,
        };
    }
}

const round = (n: number): number => Math.round(n * 10) / 10;
