// The pack section of the product form (PF-PACK, CAP-09, BR-02): rows held in the form, applied by Simpan.

export const MAX_PACKS = 5;
export const PACK_NAME_MAX = 20;

export type PackRow = {
    /** null for a row that is not saved yet. */
    id: number | null;
    name: string;
    /** Digits typed by the user: base units in one pack. */
    factor: string;
    barcode: string;
    /** A stock document uses it: the factor is locked and removing only deactivates it (server rule). */
    used: boolean;
};

export type SavedPack = { id: number; name: string; factor: number; barcode: string | null; used: boolean };

export const packRows = (packs: SavedPack[]): PackRow[] =>
    packs.map((p) => ({ id: p.id, name: p.name, factor: String(p.factor), barcode: p.barcode ?? '', used: p.used }));

export const blankPack = (): PackRow => ({ id: null, name: '', factor: '', barcode: '', used: false });

/** Base units in a pack: a whole number greater than 1, else null. */
export function parseFactor(text: string): number | null {
    const t = text.trim();
    if (!/^\d{1,7}$/.test(t)) return null;
    const n = Number(t);
    return n > 1 && n <= 1_000_000 ? n : null;
}

/** What the form sends: the factor as a number when it is one (the server rejects anything else with its message). */
export const packPayload = (rows: PackRow[]) =>
    rows.map((r) => ({
        id: r.id,
        name: r.name.trim(),
        factor: parseFactor(r.factor) ?? r.factor.trim(),
        barcode: r.barcode.trim() === '' ? null : r.barcode.trim(),
    }));

/** "1 Dus = 12 pcs", shown under a row once name and factor are valid. */
export function packSummary(row: PackRow, unitCode: string): string | null {
    const factor = parseFactor(row.factor);
    return factor === null || row.name.trim() === '' ? null : `1 ${row.name.trim()} = ${factor} ${unitCode}`;
}
