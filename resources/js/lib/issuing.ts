// The issue draft of SCR-ISSUE (docs/04 J-10, RC-04): the lines are those of receiving without a cost, plus the
// reason (BR-18) and a note. Device draft key `kasir.draft.issue.v1.{user}.{outlet}`. Quantities are integer
// thousandths; the server recomputes base quantities and removed values (CS-06).

import type { CatalogProduct } from '@/lib/catalog';
import { baseMilli, MAX_LINES, parseLines, type ReceiveLine, toRequestLines } from '@/lib/receiving';

/** Mirrors App\Support\Stock\Issue::REASONS with the labels of BR-18. */
export const ISSUE_REASONS = [
    { key: 'dipakai', label: 'Dipakai/produksi' },
    { key: 'rusak', label: 'Rusak' },
    { key: 'kedaluwarsa', label: 'Kedaluwarsa' },
    { key: 'hilang', label: 'Hilang' },
    { key: 'sampel', label: 'Sampel/promosi' },
    { key: 'retur_pemasok', label: 'Retur ke pemasok' },
    { key: 'lainnya', label: 'Lainnya' },
] as const;

/** KASIR-GAP-002: goods sent back to the supplier of a receipt, valued at that receipt's cost. */
export const SUPPLIER_RETURN = 'retur_pemasok';

/** Reasons the server writes itself: a receipt cancelled whole (DOC-CANCEL). */
const SYSTEM_REASONS: Record<string, string> = { batal_penerimaan: 'Batal penerimaan' };

export const RECEIPT_MAX = 40;

export const NOTE_MAX = 200;

export function reasonLabel(key: string | null): string | null {
    return ISSUE_REASONS.find((r) => r.key === key)?.label ?? (key === null ? null : (SYSTEM_REASONS[key] ?? null));
}

export type IssueDraft = {
    /** One of ISSUE_REASONS keys, or '' while none is chosen. */
    reason: string;
    note: string;
    /** The receipt (TB number) a supplier return sends goods back from; '' for other reasons. */
    receipt: string;
    lines: ReceiveLine[];
    /** The idempotency key kept while an outcome is unknown (RC-04). */
    uuid: string | null;
};

export const EMPTY_ISSUE: IssueDraft = { reason: '', note: '', receipt: '', lines: [], uuid: null };

export function issueDraftKey(userId: number, outletId: number): string {
    return `kasir.draft.issue.v1.${userId}.${outletId}`;
}

export function serializeIssue(draft: IssueDraft): string {
    return JSON.stringify({ v: 1, ...draft });
}

/** Reads a stored draft defensively: anything malformed yields the empty draft or drops the bad line. */
export function parseIssue(raw: string | null): IssueDraft {
    if (!raw) return EMPTY_ISSUE;
    try {
        const v = JSON.parse(raw) as Partial<IssueDraft> & { v?: number };
        if (v.v !== 1 || !Array.isArray(v.lines)) return EMPTY_ISSUE;
        return {
            reason: ISSUE_REASONS.some((r) => r.key === v.reason) ? (v.reason as string) : '',
            note: typeof v.note === 'string' ? v.note.slice(0, NOTE_MAX) : '',
            receipt: typeof v.receipt === 'string' ? v.receipt.slice(0, RECEIPT_MAX) : '',
            lines: parseLines(v.lines).slice(0, MAX_LINES),
            uuid: typeof v.uuid === 'string' ? v.uuid : null,
        };
    } catch {
        return EMPTY_ISSUE;
    }
}

export function issueHasContent(draft: IssueDraft): boolean {
    return draft.lines.length > 0 || draft.reason !== '' || draft.note.trim() !== '' || draft.receipt.trim() !== '';
}

/** BR-18: "Lainnya" needs a note; the server message is repeated so the screen and the server agree. */
export function noteError(draft: Pick<IssueDraft, 'reason' | 'note'>): string | null {
    return draft.reason === 'lainnya' && draft.note.trim() === '' ? 'Tulis alasan pengeluaran.' : null;
}

/** KASIR-GAP-002: a supplier return names its receipt; the server message is repeated. */
export function receiptError(draft: Pick<IssueDraft, 'reason' | 'receipt'>): string | null {
    return draft.reason === SUPPLIER_RETURN && draft.receipt.trim() === ''
        ? 'Isi nomor penerimaan barang yang diretur.'
        : null;
}

/** The receipt number sent with the issue: only for a supplier return. */
export function receiptNumber(draft: Pick<IssueDraft, 'reason' | 'receipt'>): string | null {
    const value = draft.receipt.trim();
    return draft.reason === SUPPLIER_RETURN && value !== '' ? value : null;
}

/**
 * BR-14 as a preview: per product the base quantity of all its valid lines against the balance the catalog holds.
 * Returns the available quantity (thousandths, never below zero) of every product that falls short. The server
 * answers with the locked balance; this only lets the line say so before saving.
 */
export function shortages(lines: ReceiveLine[], byId: Map<number, CatalogProduct>): Map<number, number> {
    const totals = new Map<number, number>();
    for (const line of lines) {
        const product = byId.get(line.productId);
        if (!product) continue;
        const base = baseMilli(line, product);
        if (base !== null) totals.set(line.productId, (totals.get(line.productId) ?? 0) + base);
    }
    const out = new Map<number, number>();
    for (const [id, total] of totals) {
        const product = byId.get(id) as CatalogProduct;
        if (total > product.stockMilli) out.set(id, Math.max(0, product.stockMilli));
    }
    return out;
}

export { toRequestLines };
