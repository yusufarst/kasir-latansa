// Product labels (PROD-LABELS, CAP-16, docs/04 PR-07): the dialog's own check before it asks the server,
// which repeats every rule (quantity, size, code of this product, code that fits the size).

export const LABEL_MIN_QTY = 1;
export const LABEL_MAX_QTY = 200;

export type LabelSize = '58' | '80' | 'a4';

/** 'Jumlah label 1 sampai 200.' for anything but a whole number in range, else null. */
export function labelQtyError(input: string): string | null {
    const text = input.trim();
    if (!/^\d+$/.test(text)) return 'Jumlah label 1 sampai 200.';
    const n = Number(text);
    return n < LABEL_MIN_QTY || n > LABEL_MAX_QTY ? 'Jumlah label 1 sampai 200.' : null;
}
