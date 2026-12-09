// Product import (SCR-IMPORT, CAP-12, D-07): the file check before upload, the preview upload and the labels of
// the commit button and the result (contracts IMP-PREVIEW, IMP-COMMIT). The server repeats every check.

import { HttpError } from '@/lib/http';

export const IMPORT_MAX_BYTES = 2 * 1024 * 1024;
export const IMPORT_MAX_ROWS = 5000;

export type ImportRow = {
    row: number;
    name: string;
    code: string | null;
    category: string | null;
    unit: string | null;
    price: number;
    stock_milli: number;
    errors: string[];
};

export type ImportPreview = {
    /** Only a preview without row errors gets a token: it is also the idempotency key of the commit. */
    token: string | null;
    totals: { rows: number; valid: number; invalid: number; categories: number; stock_lines: number };
    rows: ImportRow[];
    hidden: number;
    ignored: string[];
};

export type ImportResult = {
    products: number;
    categories: number;
    stock_lines: number;
    document: string | null;
    replayed?: boolean;
};

/** A file the server would refuse by type or size, or null. */
export function fileProblem(file: { name: string; size: number }): string | null {
    if (!/\.(xlsx|csv)$/i.test(file.name)) return 'Format file harus .xlsx atau .csv.';
    if (file.size === 0) return 'File kosong.';
    if (file.size > IMPORT_MAX_BYTES) return 'File terlalu besar. Maksimal 2 MB.';
    return null;
}

/** IMP-COMMIT: the primary button names its consequence, or says how many rows to fix first. */
export function commitLabel(totals: Pick<ImportPreview['totals'], 'rows' | 'invalid'>): string {
    return totals.invalid > 0 ? `Perbaiki ${totals.invalid} baris dulu` : `Impor ${totals.rows} produk`;
}

/** IMP-COMMIT ok message. */
export function resultMessage(result: Pick<ImportResult, 'products' | 'stock_lines'>): string {
    return `Impor selesai: ${result.products} produk, ${result.stock_lines} stok awal.`;
}

function xsrfToken(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/** IMP-PREVIEW: uploads the file for checking; nothing is saved. Throws HttpError with the server's envelope. */
export async function uploadPreview(url: string, file: File, signal?: AbortSignal): Promise<ImportPreview> {
    const body = new FormData();
    body.append('file', file);
    let res: Response;
    try {
        res = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            signal,
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrfToken() },
            body,
        });
    } catch (e) {
        if (e instanceof DOMException && e.name === 'AbortError') throw e;
        throw new HttpError(0, null);
    }
    const text = await res.text();
    let data: unknown;
    try {
        data = text ? JSON.parse(text) : null;
    } catch {
        data = null;
    }
    if (!res.ok) {
        const envelope = (data as { error?: ConstructorParameters<typeof HttpError>[1] } | null)?.error ?? null;
        throw new HttpError(res.status, envelope);
    }
    return data as ImportPreview;
}

/** The message beside the file picker for a failed request: the file field of the envelope, else its message. */
export function fileMessage(error: unknown): string {
    if (error instanceof HttpError) {
        if (error.status === 0) return 'Tidak bisa terhubung. Periksa koneksi, lalu coba lagi.';
        if (error.status === 413) return 'File terlalu besar. Maksimal 2 MB.';
        const field = error.body?.fields?.file;
        const text = Array.isArray(field) ? field[0] : field;
        if (text) return text;
        return error.body?.message ?? 'Terjadi kesalahan di server. Coba lagi.';
    }
    return 'Terjadi kesalahan. Coba lagi.';
}
