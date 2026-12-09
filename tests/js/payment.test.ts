// CAP-21 (VS13): lib/payment.ts mirrors BR-07 and App\Support\Sales\Checkout::settle for the split payment rows.
import { describe, expect, it } from 'vitest';

import { formatMoney } from '@/lib/format';
import {
    addRow,
    canAddRow,
    cashRowOf,
    initialRows,
    MAX_PAY_ROWS,
    nextMethod,
    nonCashTotal,
    type PayRow,
    type PaymentMethod,
    removeRow,
    setRowMethod,
    settle,
    toPayments,
} from '@/lib/payment';

const CASH: PaymentMethod = { id: 1, name: 'Tunai', kind: 'cash', requiresReference: false };
const QRIS: PaymentMethod = { id: 2, name: 'QRIS', kind: 'noncash', requiresReference: false };
const TRANSFER: PaymentMethod = { id: 3, name: 'Transfer', kind: 'noncash', requiresReference: true };
const methods = [CASH, QRIS, TRANSFER];

const cash = (key: number, tendered: number | null): PayRow => ({
    key,
    methodId: 1,
    amount: null,
    tendered,
    reference: '',
});
const noncash = (key: number, method: PaymentMethod, amount: number | null, reference = ''): PayRow => ({
    key,
    methodId: method.id,
    amount,
    tendered: null,
    reference,
});

describe('settle (BR-07)', () => {
    it('cash alone: change is tendered minus the total', () => {
        expect(settle(125_000, [cash(1, 150_000)], methods)).toMatchObject({
            due: 125_000,
            outstanding: 0,
            change: 25_000,
            reason: null,
        });
    });

    it('cash alone, short or not yet entered: "Uang kurang"', () => {
        expect(settle(125_000, [cash(1, null)], methods).reason).toBe(`Uang kurang ${formatMoney(125_000)}`);
        expect(settle(125_000, [cash(1, 100_000)], methods)).toMatchObject({
            outstanding: 25_000,
            change: 0,
            reason: `Uang kurang ${formatMoney(25_000)}`,
        });
    });

    it('example: QRIS 100.000 + cash tendered 50.000 on 125.000 applies 25.000 and gives 25.000 change', () => {
        const s = settle(125_000, [noncash(1, QRIS, 100_000), cash(2, 50_000)], methods);
        expect(s).toMatchObject({ due: 25_000, outstanding: 0, change: 25_000, reason: null, rowErrors: {} });
    });

    it('a cash row that does not cover what non-cash leaves is short by the rest', () => {
        const s = settle(125_000, [noncash(1, QRIS, 100_000), cash(2, 20_000)], methods);
        expect(s).toMatchObject({
            due: 25_000,
            outstanding: 5_000,
            change: 0,
            reason: `Uang kurang ${formatMoney(5_000)}`,
        });
    });

    it('non-cash rows alone must add up exactly', () => {
        expect(settle(50_000, [noncash(1, QRIS, 30_000), noncash(2, QRIS, 20_000)], methods)).toMatchObject({
            outstanding: 0,
            reason: null,
        });
        expect(settle(50_000, [noncash(1, QRIS, 30_000)], methods)).toMatchObject({
            outstanding: 20_000,
            reason: `Uang kurang ${formatMoney(20_000)}`,
        });
    });

    it('refuses non-cash above what is still due, on the row that crosses it', () => {
        const s = settle(125_000, [noncash(1, QRIS, 100_000), noncash(2, QRIS, 30_000)], methods);
        expect(s.rowErrors).toEqual({ 2: 'Jumlah melebihi sisa tagihan.' });
        expect(s.reason).toBe('Jumlah melebihi sisa tagihan.');
        expect(settle(125_000, [noncash(1, QRIS, 130_000)], methods).rowErrors).toEqual({
            1: 'Jumlah melebihi sisa tagihan.',
        });
    });

    it('refuses a second cash row and a cash row when non-cash already pays everything', () => {
        expect(settle(100_000, [cash(1, 100_000), cash(2, 100_000)], methods).rowErrors).toEqual({
            2: 'Tunai hanya boleh satu kali.',
        });
        expect(settle(100_000, [noncash(1, QRIS, 100_000), cash(2, 10_000)], methods).reason).toBe(
            'Tagihan sudah lunas tanpa tunai.',
        );
    });

    it('needs an amount, and a reference where the method asks for one', () => {
        expect(settle(50_000, [noncash(1, QRIS, null)], methods).reason).toBe('Isi jumlah pembayaran.');
        expect(settle(50_000, [noncash(1, QRIS, 0)], methods).reason).toBe('Isi jumlah pembayaran.');
        expect(settle(50_000, [noncash(1, TRANSFER, 50_000)], methods).reason).toBe('Isi nomor referensi pembayaran.');
        expect(settle(50_000, [noncash(1, TRANSFER, 50_000, ' TF-1 ')], methods).reason).toBeNull();
    });

    it('has nothing to pay with when no method is active', () => {
        expect(settle(50_000, [], []).reason).toBe('Belum ada metode pembayaran aktif.');
    });
});

describe('rows', () => {
    it('starts with cash when the outlet has it, else the first method; non-cash starts at the total', () => {
        expect(initialRows(50_000, methods)).toEqual([cash(1, null)]);
        expect(initialRows(50_000, [QRIS, TRANSFER])).toEqual([noncash(1, QRIS, 50_000)]);
        expect(initialRows(50_000, [])).toEqual([]);
    });

    it('offers cash first, then a non-cash method, and nothing when none is left', () => {
        expect(nextMethod([noncash(1, QRIS, 10_000)], methods)).toBe(CASH);
        expect(nextMethod([cash(1, null)], methods)).toBe(QRIS);
        expect(nextMethod([cash(1, null)], [CASH])).toBeNull();
        expect(nextMethod([noncash(1, QRIS, 1)], [QRIS])).toBe(QRIS);
    });

    it('can add a row only while something is still due', () => {
        expect(canAddRow(125_000, [cash(1, null)], methods)).toBe(true);
        expect(canAddRow(125_000, [noncash(1, QRIS, 125_000)], methods)).toBe(false);
        expect(canAddRow(125_000, [noncash(1, QRIS, 100_000)], methods)).toBe(true);
        expect(canAddRow(125_000, [cash(1, null)], [CASH])).toBe(false);
        expect(canAddRow(125_000, [], methods)).toBe(false);
        const full = Array.from({ length: MAX_PAY_ROWS }, (_, i) => noncash(i + 1, QRIS, 1));
        expect(canAddRow(125_000, full, methods)).toBe(false);
    });

    it('adds a non-cash row next to cash empty, and cash next to a partial non-cash amount', () => {
        expect(addRow(125_000, [cash(1, null)], methods)).toEqual([cash(1, null), noncash(2, QRIS, null)]);
        expect(addRow(125_000, [noncash(1, QRIS, 100_000)], methods)).toEqual([
            noncash(1, QRIS, 100_000),
            cash(2, null),
        ]);
        // Without a cash method the new non-cash row takes what is still due.
        expect(addRow(125_000, [noncash(1, QRIS, 100_000)], [QRIS, TRANSFER])).toEqual([
            noncash(1, QRIS, 100_000),
            noncash(2, QRIS, 25_000),
        ]);
    });

    it('removes a row and recomputes: a lone non-cash row pays the whole total again', () => {
        const rows = [noncash(1, QRIS, 100_000), cash(2, 50_000)];
        expect(removeRow(125_000, rows, 2, methods)).toEqual([noncash(1, QRIS, 125_000)]);
        expect(removeRow(125_000, rows, 1, methods)).toEqual([cash(2, 50_000)]);
        expect(removeRow(125_000, [cash(1, 5)], 1, methods)).toEqual([cash(1, 5)]);
        const three = [noncash(1, QRIS, 50_000), noncash(2, TRANSFER, 25_000, 'x'), cash(3, null)];
        expect(removeRow(125_000, three, 3, methods)).toEqual([
            noncash(1, QRIS, 50_000),
            noncash(2, TRANSFER, 25_000, 'x'),
        ]);
    });

    it('switches a row to another method, dropping the other kind of entry', () => {
        // Alone, a non-cash row takes the whole total again; the reference goes with the old method.
        expect(setRowMethod(125_000, [noncash(1, QRIS, 100_000, 'ref')], 1, TRANSFER, methods)).toEqual([
            noncash(1, TRANSFER, 125_000),
        ]);
        // Next to a cash row it keeps no default amount: the cash row takes the rest.
        const withCash = [noncash(1, QRIS, 100_000, 'ref'), cash(2, 50_000)];
        expect(setRowMethod(125_000, withCash, 1, TRANSFER, methods)[0]).toEqual(noncash(1, TRANSFER, null));
        expect(setRowMethod(125_000, [noncash(1, QRIS, 100_000)], 1, CASH, methods)).toEqual([cash(1, null)]);
        // Next to another non-cash row it takes what that row leaves.
        const two = [noncash(1, QRIS, 40_000), noncash(2, QRIS, 10_000)];
        expect(setRowMethod(125_000, two, 2, TRANSFER, methods)[1]).toEqual(noncash(2, TRANSFER, 85_000));
    });

    it('tells the cash row and the non-cash sum', () => {
        const rows = [noncash(1, QRIS, 30_000), cash(2, 5), noncash(3, TRANSFER, 20_000)];
        expect(cashRowOf(rows, methods)?.key).toBe(2);
        expect(nonCashTotal(rows, methods)).toBe(50_000);
        expect(cashRowOf([noncash(1, QRIS, 1)], methods)).toBeNull();
    });

    it('builds the checkout payments in row order', () => {
        const rows = [noncash(1, QRIS, 100_000, ' QR-1 '), noncash(2, TRANSFER, 5_000, ''), cash(3, 50_000)];
        expect(toPayments(rows, methods)).toEqual([
            { payment_method_id: 2, amount: 100_000, reference: 'QR-1' },
            { payment_method_id: 3, amount: 5_000 },
            { payment_method_id: 1, tendered: 50_000 },
        ]);
    });
});
