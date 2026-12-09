// A scanned or typed code that looks like a sale number of this outlet (IS-11, PR-02): `KODE-YYMMDD-NNNN`, with or
// without the dashes (the receipt code is the number without dashes in Code 128). Anchored on the outlet code and
// on a real month and day, so an ordinary barcode of digits is never taken for a receipt.

const escape = (text: string): string => text.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');

/** The number with dashes (`LTS1-261205-0007`) when the code is shaped like one of this outlet's sale numbers, else null. */
export function parseSaleNumber(code: string, outletCode: string): string | null {
    const kode = outletCode.trim().toUpperCase();
    if (kode === '') return null;
    const m = new RegExp(`^${escape(kode)}-?(\\d{2})(\\d{2})(\\d{2})-?(\\d{4,})$`, 'i').exec(code.trim());
    if (!m) return null;
    const month = Number(m[2]);
    const day = Number(m[3]);
    if (month < 1 || month > 12 || day < 1 || day > 31) return null;
    return `${kode}-${m[1]}${m[2]}${m[3]}-${m[4]}`;
}
