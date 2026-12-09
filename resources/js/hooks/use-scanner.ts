import { useLayoutEffect, useRef } from 'react';

import {
    classifyTarget,
    DoubleReadFilter,
    GROUP_SEPARATOR,
    SCAN_ROUTE_EVENT,
    SCAN_ROUTER,
    ScanDetector,
    SILENCE_END_MS,
    type ScanRoute,
    type ScanTarget,
} from '@/lib/scanner';

export type ScanEvent = {
    /** The raw characters of the burst; normalize with normalizeCode. */
    raw: string;
    via: 'enter' | 'silence';
    /** Where the burst started: the scan field, another input (restored, IS-15) or outside any input (IS-17). */
    target: ScanTarget;
};

type Options = {
    enabled?: boolean;
    gapMs: number;
    /** A scan that is accepted: scan field or focus outside an input. */
    onScan: (event: ScanEvent) => void;
    /** A burst landed in a non-scan field; the field has been restored (IS-15). */
    onIgnored: () => void;
};

function setInputValue(el: HTMLInputElement | HTMLTextAreaElement, value: string): void {
    if (el.value === value) return;
    const proto = el instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
    Object.getOwnPropertyDescriptor(proto, 'value')?.set?.call(el, value);
    el.dispatchEvent(new Event('input', { bubbles: true }));
}

/**
 * The document-level capture-phase scan listener of IS-05 (COMMON-STANDARD §8): classifies key streams with
 * ScanDetector, suppresses the suffix key (CS-02), restores fields that are not scan fields (IS-15), routes
 * bursts typed with focus outside any input (IS-17) and drops device double reads (IS-18).
 */
export function useScanner({ enabled = true, gapMs, onScan, onIgnored }: Options): void {
    const handlers = useRef({ onScan, onIgnored });
    useLayoutEffect(() => {
        handlers.current = { onScan, onIgnored };
    });

    // A layout effect: the listener is in place when the page is first painted, so a scan fired as soon as the
    // scan field shows up keeps its first characters (a passive effect could run after them).
    useLayoutEffect(() => {
        if (!enabled) return;
        const detector = new ScanDetector(gapMs);
        const doubles = new DoubleReadFilter();
        let timer: number | undefined;
        let start: { el: HTMLElement | null; value: string } = { el: null, value: '' };

        const deliver = (code: string, via: 'enter' | 'silence', now: number) => {
            const el = start.el;
            const target = classifyTarget(el);
            const field = el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement ? el : null;
            // The burst never stays in a field: a scan field is cleared, another field gets its old value back.
            if (field && target !== 'outside') setInputValue(field, start.value);
            const announce = (route: ScanRoute) =>
                window.dispatchEvent(
                    new CustomEvent(SCAN_ROUTE_EVENT, {
                        detail: { ...SCAN_ROUTER, route, via, target, length: code.length },
                    }),
                );
            if (target === 'other-input') {
                announce('blocked');
                handlers.current.onIgnored();
                return;
            }
            if (!doubles.accept(code, now)) {
                announce('duplicate');
                return;
            }
            announce('handled');
            handlers.current.onScan({ raw: code, via, target });
        };

        const onKeyDown = (e: KeyboardEvent) => {
            if (e.isComposing) return;
            // When the key arrived, not when this handler runs: on a busy main thread queued keys are handled
            // in a clump, and handler time would stretch the gaps of a real burst past the burst gap.
            const now = e.timeStamp > 0 ? e.timeStamp : performance.now();
            const target = e.target instanceof HTMLElement ? e.target : null;

            if (e.key === 'Enter') {
                window.clearTimeout(timer);
                const outcome = detector.enter(now);
                if (outcome.kind === 'scan') {
                    e.preventDefault();
                    e.stopPropagation();
                    deliver(outcome.scan.code, 'enter', now);
                } else if (outcome.kind === 'suppress') {
                    e.preventDefault();
                    e.stopPropagation();
                }
                return;
            }

            const gs = e.ctrlKey && e.key === ']';
            if ((e.ctrlKey || e.metaKey || e.altKey) && !gs) return;
            if (e.key.length !== 1 && !gs) return;
            const ch = gs ? GROUP_SEPARATOR : e.key;

            // Space on a focused control right after a burst must not activate it (CS-01, CS-02).
            const onControl = target !== null && classifyTarget(target) === 'outside';
            if (onControl && ch === ' ' && (detector.isRecent(now) || detector.pending() !== '')) {
                e.preventDefault();
            }

            detector.char(ch, now);
            if (detector.pending().length === 1) {
                const field =
                    target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement ? target : null;
                start = { el: target, value: field?.value ?? '' };
            }
            window.clearTimeout(timer);
            timer = window.setTimeout(() => {
                const t = performance.now();
                const scan = detector.silence(t);
                if (scan) deliver(scan.code, 'silence', t);
            }, SILENCE_END_MS);
        };

        document.addEventListener('keydown', onKeyDown, true);
        return () => {
            document.removeEventListener('keydown', onKeyDown, true);
            window.clearTimeout(timer);
        };
    }, [enabled, gapMs]);
}
