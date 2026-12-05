// Quick cash suggestions and cash denominations (docs/04 §9.9). Integer rupiah only.

const STEPS = [5_000, 10_000, 20_000, 50_000, 100_000];

/** For each step the smallest multiple strictly above the amount due: distinct, ascending, at most four. */
export function quickCash(due: number): number[] {
    if (!Number.isSafeInteger(due) || due < 0) return [];
    const out = new Set<number>();
    for (const m of STEPS) out.add((Math.floor(due / m) + 1) * m);
    return [...out].sort((a, b) => a - b).slice(0, 4);
}

/** Denominations of the shift count, largest first; "Lainnya (Rp)" is a free amount added on top. */
export const DENOMINATIONS = [100_000, 50_000, 20_000, 10_000, 5_000, 2_000, 1_000, 500, 200, 100] as const;

/** Total of the counted notes and coins (denomination → count) plus the "Lainnya" amount. */
export function denominationTotal(counts: Partial<Record<number, number>>, other = 0): number {
    let total = other;
    for (const d of DENOMINATIONS) total += d * (counts[d] ?? 0);
    return total;
}
