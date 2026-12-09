// POS-MULTIPLIER (IS-10): typing `n*` in the scan field sets the quantity of the next add. The syntax is
// parseMultiplier (lib/scanner.ts); these helpers decide what typed text means and what a pending multiplier does.

import { parseMultiplier } from '@/lib/scanner';

export const MULTIPLIER_INVALID = 'Jumlah tidak valid.';

export type TypedMultiplier = { kind: 'none' } | { kind: 'invalid' } | { kind: 'set'; milli: number };

/**
 * Digits (with a separator) followed by `*` are a multiplier attempt; anything else is a code or a search.
 * Decimals pass here and are refused at the add, when the unit of the product is known.
 */
export function readTypedMultiplier(text: string): TypedMultiplier {
    if (!/^[\d.,]+\*$/.test(text.trim())) return { kind: 'none' };
    const milli = parseMultiplier(text, true);
    return milli === null ? { kind: 'invalid' } : { kind: 'set', milli };
}

/** The quantity of an add: `baseMilli` (1 unit, or a pack's factor) times the pending multiplier; refused for decimals on whole units. */
export function applyMultiplier(
    baseMilli: number,
    pendingMilli: number | null,
    allowsDecimal: boolean,
): { ok: true; qtyMilli: number } | { ok: false } {
    if (pendingMilli === null) return { ok: true, qtyMilli: baseMilli };
    if (pendingMilli % 1000 !== 0 && !allowsDecimal) return { ok: false };
    return { ok: true, qtyMilli: Math.trunc((baseMilli * pendingMilli) / 1000) };
}
