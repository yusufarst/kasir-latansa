// The client side of the product import (SCR-IMPORT) and of the label dialog (PROD-LABELS): pure helpers only;
// the server repeats every rule and tests/Feature/ImportTest.php and LabelTest.php cover them.
import { describe, expect, it } from 'vitest';

import { HttpError } from '@/lib/http';
import { LABEL_MAX_QTY, labelQtyError } from '@/lib/labels';
import { commitLabel, fileMessage, fileProblem, IMPORT_MAX_BYTES, resultMessage } from '@/lib/product-import';

describe('fileProblem', () => {
    it('accepts .xlsx and .csv up to 2 MB, in any letter case', () => {
        expect(fileProblem({ name: 'produk.xlsx', size: 1000 })).toBeNull();
        expect(fileProblem({ name: 'PRODUK.CSV', size: IMPORT_MAX_BYTES })).toBeNull();
    });

    it('refuses other types, empty files and files over 2 MB', () => {
        expect(fileProblem({ name: 'produk.xls', size: 1000 })).toBe('Format file harus .xlsx atau .csv.');
        expect(fileProblem({ name: 'produk.csv.exe', size: 1000 })).toBe('Format file harus .xlsx atau .csv.');
        expect(fileProblem({ name: 'produk.csv', size: 0 })).toBe('File kosong.');
        expect(fileProblem({ name: 'produk.xlsx', size: IMPORT_MAX_BYTES + 1 })).toBe(
            'File terlalu besar. Maksimal 2 MB.',
        );
    });
});

describe('commitLabel and resultMessage (IMP-COMMIT)', () => {
    it('names the consequence, or how many rows to fix first', () => {
        expect(commitLabel({ rows: 120, invalid: 0 })).toBe('Impor 120 produk');
        expect(commitLabel({ rows: 120, invalid: 3 })).toBe('Perbaiki 3 baris dulu');
        expect(resultMessage({ products: 120, stock_lines: 87 })).toBe('Impor selesai: 120 produk, 87 stok awal.');
    });
});

describe('fileMessage', () => {
    it('prefers the message of the file field, then the envelope, then a generic one', () => {
        const withField = new HttpError(422, {
            code: 'VALIDATION',
            message: 'Periksa isian yang ditandai.',
            fields: { file: ['File kosong.'] },
        });
        expect(fileMessage(withField)).toBe('File kosong.');
        expect(
            fileMessage(new HttpError(409, { code: 'NUMBERING_BLOCKED', message: 'Penomoran dokumen dikunci.' })),
        ).toBe('Penomoran dokumen dikunci.');
        expect(fileMessage(new HttpError(0, null))).toBe('Tidak bisa terhubung. Periksa koneksi, lalu coba lagi.');
        expect(fileMessage(new HttpError(413, null))).toBe('File terlalu besar. Maksimal 2 MB.');
        expect(fileMessage(new Error('x'))).toBe('Terjadi kesalahan. Coba lagi.');
    });
});

describe('labelQtyError (PROD-LABELS)', () => {
    it('allows whole numbers from 1 to 200', () => {
        expect(labelQtyError('1')).toBeNull();
        expect(labelQtyError(' 200 ')).toBeNull();
        expect(LABEL_MAX_QTY).toBe(200);
    });

    it('refuses everything else', () => {
        for (const bad of ['', '0', '201', '-1', '1.5', 'abc', '1e2']) {
            expect(labelQtyError(bad), bad).toBe('Jumlah label 1 sampai 200.');
        }
    });
});
