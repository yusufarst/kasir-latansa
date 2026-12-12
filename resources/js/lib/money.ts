// Whole-rupiah arithmetic mirroring App\Support\Money (BR-01, docs/03 §8). Display only: the server recomputes.

/** The largest amount any money input takes, as App\Support\Money::MAX (docs/03 §12, KASIR-DEF-009). */
export const MAX_MONEY = 999_999_999;

/** round(a × b ÷ c), half away from zero, with exact BigInt arithmetic. */
export function mulDiv(a: number | bigint, b: number | bigint, c: number | bigint): number {
    const n = BigInt(a) * BigInt(b);
    const d = BigInt(c);
    if (d === 0n) throw new RangeError('Division by zero');
    const negative = n < 0n !== d < 0n;
    const an = n < 0n ? -n : n;
    const ad = d < 0n ? -d : d;
    const q = an / ad;
    const r = an % ad;
    const rounded = r * 2n >= ad ? q + 1n : q;
    return Number(negative ? -rounded : rounded);
}

/** Line amount for a quantity in thousandths and a unit price (BR-03). */
export function lineAmount(qtyMilli: number, unitPrice: number): number {
    return mulDiv(qtyMilli, unitPrice, 1000);
}

/** round(amount × basisPoints ÷ 10000) (BR-04). */
export function percent(amount: number, basisPoints: number): number {
    return mulDiv(amount, basisPoints, 10000);
}

/** Proportional allocation: floors, then leftovers to the largest remainders, ties to the earlier index (BR-04). */
export function allocate(total: number, weights: number[]): number[] {
    const sum = weights.reduce((s, w) => s + BigInt(w), 0n);
    if (weights.length === 0 || sum <= 0n) return weights.map(() => 0);
    const t = BigInt(total);
    const parts = weights.map((w) => (t * BigInt(w)) / sum);
    const rems = weights.map((w) => (t * BigInt(w)) % sum);
    let left = t - parts.reduce((s, p) => s + p, 0n);
    const order = weights.map((_, i) => i).sort((x, y) => (rems[y] > rems[x] ? 1 : rems[y] < rems[x] ? -1 : x - y));
    for (const i of order) {
        if (left <= 0n) break;
        parts[i] += 1n;
        left -= 1n;
    }
    return parts.map(Number);
}

/** Parse Indonesian money input ("1.250.000", "Rp 12.500", "12500"); null when invalid. */
export function parseMoney(input: string): number | null {
    let s = input.replace(/[\s\u00a0]/g, '');
    const negative = s.startsWith('-');
    s = s.replace(/^-/, '').replace(/^rp/i, '');
    if (!/^(\d{1,3}(\.\d{3})+|\d+)$/.test(s)) return null;
    const value = Number(s.replace(/\./g, ''));
    if (!Number.isSafeInteger(value)) return null;
    return negative ? -value : value;
}
