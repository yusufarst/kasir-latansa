// Quantities in thousandths of the base unit (BR-02), mirroring App\Support\Qty.

export const QTY_SCALE = 1000;

/** "1,25" or "1.25" → 1250; up to three decimals, no thousand separators; null when invalid. */
export function parseQty(input: string, allowDecimal = true): number | null {
    const m = /^(-?)(\d+)(?:[.,](\d{1,3}))?$/.exec(input.trim());
    if (!m) return null;
    const fraction = m[3] ?? '';
    if (!allowDecimal && fraction !== '' && Number(fraction) !== 0) return null;
    const milli = Number(m[2]) * QTY_SCALE + Number(fraction.padEnd(3, '0') || '0');
    if (!Number.isSafeInteger(milli)) return null;
    return m[1] === '-' ? -milli : milli;
}

export function isWholeQty(milli: number): boolean {
    return milli % QTY_SCALE === 0;
}

/** Thousandths → an editable field value: 1250 → "1,25", 48000 → "48", 0 → "0" (no grouping, so parseQty reads it back). */
export function qtyToInput(milli: number): string {
    const abs = Math.abs(milli);
    const fraction = String(abs % QTY_SCALE)
        .padStart(3, '0')
        .replace(/0+$/, '');
    return `${milli < 0 ? '-' : ''}${Math.floor(abs / QTY_SCALE)}${fraction ? `,${fraction}` : ''}`;
}
