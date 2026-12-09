// Barcode scanner input rules IS-05, IS-06, IS-10, IS-17 and IS-18 (COMMON-STANDARD §8, docs/04 §9.1) as pure,
// clock-injected logic. The DOM listener in hooks/use-scanner.ts only feeds key events and times into it.

export const BURST_GAP_MS = 35;
export const BURST_GAP_MIN_MS = 20;
export const BURST_GAP_MAX_MS = 80;
export const BURST_MIN_CHARS = 4;
export const SILENCE_END_MS = 100;
export const DOUBLE_READ_MS = 250;
/** CS-01: Enter or Space on a commit control is ignored for this long after a scan burst ended. */
export const COMMIT_GUARD_MS = 500;
export const MAX_CODE_LENGTH = 64;
export const GROUP_SEPARATOR = '\u001d';

export const MSG_TOO_LONG = 'Kode terlalu panjang (maks. 64 karakter).';
export const MSG_GS1 = 'Kode GS1 belum didukung. Scan barcode lain atau ketik kodenya.';
export const MSG_IGNORED = 'Scan diabaikan. Selesaikan atau tutup jendela ini dulu.';

export function clampGap(ms: number): number {
    if (!Number.isFinite(ms)) return BURST_GAP_MS;
    return Math.min(BURST_GAP_MAX_MS, Math.max(BURST_GAP_MIN_MS, Math.round(ms)));
}

export type ScanEnd = { code: string; via: 'enter' | 'silence' };
export type EnterOutcome = { kind: 'scan'; scan: ScanEnd } | { kind: 'suppress' } | { kind: 'pass' };

/**
 * Classifies a stream of printable characters. A scan is a run of at least four characters with every gap at or
 * below the burst gap; it ends on Enter or after 100 ms of silence. Anything slower is typing.
 */
export class ScanDetector {
    private run = '';
    private lastCharAt = Number.NEGATIVE_INFINITY;
    private lastScanEndAt = Number.NEGATIVE_INFINITY;

    constructor(private gapMs: number = BURST_GAP_MS) {}

    setGap(ms: number): void {
        this.gapMs = clampGap(ms);
    }

    /** Feeds one printable character; a gap above the burst gap starts a new run (the earlier text was typing). */
    char(ch: string, at: number): void {
        if (at - this.lastCharAt > this.gapMs) this.run = '';
        this.run += ch;
        this.lastCharAt = at;
    }

    /** True while the current run already qualifies as a scan (≥ 4 characters, every gap within the burst gap). */
    isBurst(): boolean {
        return this.run.length >= BURST_MIN_CHARS;
    }

    /** Characters of the current run (typing included); empty when none. */
    pending(): string {
        return this.run;
    }

    /** CS-02: a scan is in progress or ended within the commit guard window. */
    isRecent(at: number): boolean {
        return this.isBurst() ? at - this.lastCharAt <= COMMIT_GUARD_MS : at - this.lastScanEndAt <= COMMIT_GUARD_MS;
    }

    /** Enter ends a scan, is suppressed right after one (CS-02), or is ordinary. */
    enter(at: number): EnterOutcome {
        if (this.isBurst() && at - this.lastCharAt <= SILENCE_END_MS) {
            const code = this.run;
            this.finish(at);
            return { kind: 'scan', scan: { code, via: 'enter' } };
        }
        const recent = at - this.lastScanEndAt <= COMMIT_GUARD_MS;
        this.run = '';
        return recent ? { kind: 'suppress' } : { kind: 'pass' };
    }

    /** The 100 ms silence timer fired: a qualifying run is a scan, a short one was typing. */
    silence(at: number): ScanEnd | null {
        if (!this.isBurst()) {
            this.run = '';
            return null;
        }
        const code = this.run;
        this.finish(at);
        return { code, via: 'silence' };
    }

    reset(): void {
        this.run = '';
        this.lastCharAt = Number.NEGATIVE_INFINITY;
        this.lastScanEndAt = Number.NEGATIVE_INFINITY;
    }

    private finish(at: number): void {
        this.run = '';
        this.lastScanEndAt = at;
    }
}

/** IS-18: the same code within 250 ms of its previous read is a device double read. */
export class DoubleReadFilter {
    private code: string | null = null;
    private at = Number.NEGATIVE_INFINITY;

    accept(code: string, at: number): boolean {
        const duplicate = this.code === code && at - this.at < DOUBLE_READ_MS;
        this.code = code;
        this.at = at;
        return !duplicate;
    }
}

export type Normalized = { ok: true; code: string } | { ok: false; error: string };

const isEdgeChar = (ch: string): boolean => {
    const c = ch.charCodeAt(0);
    return c <= 0x20 || c === 0x7f || /\s/.test(ch);
};

function trimEdges(raw: string): string {
    let start = 0;
    let end = raw.length;
    while (start < end && isEdgeChar(raw[start])) start++;
    while (end > start && isEdgeChar(raw[end - 1])) end--;
    return raw.slice(start, end);
}

/** IS-06: trim whitespace and control characters at both ends; keep case and leading zeros; refuse GS1 and long codes. */
export function normalizeCode(raw: string, max = MAX_CODE_LENGTH): Normalized {
    if (raw.includes(GROUP_SEPARATOR)) return { ok: false, error: MSG_GS1 };
    const code = trimEdges(raw);
    if (code === '') return { ok: false, error: '' };
    if (code.length > max) return { ok: false, error: MSG_TOO_LONG };
    return { ok: true, code };
}

/** IS-10: "12*" → 12000; 1–9999 (decimals up to three places when the unit allows them); null when not a multiplier. */
export function parseMultiplier(text: string, allowsDecimal = false): number | null {
    const m = /^(\d{1,4})(?:[.,](\d{1,3}))?\*$/.exec(text.trim());
    if (!m) return null;
    if (m[2] !== undefined && !allowsDecimal) return null;
    const milli = Number(m[1]) * 1000 + Number((m[2] ?? '').padEnd(3, '0') || '0');
    return milli >= 1000 && milli <= 9_999_000 ? milli : null;
}

/**
 * SHELL-HID-SCAN: the scan router announces every burst it routes on `window` (like the sound event), so tests and
 * diagnostics can observe it: `handled` went to the screen's scan handler, `blocked` landed in another field, `duplicate`
 * was a device double read (IS-18). A scan behind a dialog is refused by the screen itself (IS-15).
 */
export const SCAN_ROUTE_EVENT = 'kasir:scan-route';
export const SCAN_ROUTER = { action: 'SHELL-HID-SCAN' } as const;
export type ScanRoute = 'handled' | 'blocked' | 'duplicate';

export type ScanTarget = 'scan-field' | 'other-input' | 'outside';

/** IS-15 and IS-17: where a burst landed. A scan field takes it, another input is restored, anything else is routed. */
export function classifyTarget(
    el: { tagName?: string; isContentEditable?: boolean; dataset?: DOMStringMap } | null,
): ScanTarget {
    if (!el) return 'outside';
    if (el.dataset && el.dataset.scanField !== undefined) return 'scan-field';
    const tag = (el.tagName ?? '').toUpperCase();
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || el.isContentEditable) return 'other-input';
    return 'outside';
}
