// Split payment rows of the Kasir payment dialog (CAP-21, BR-07), mirroring App\Support\Sales\Checkout::settle:
// at most one cash row, every non-cash amount above Rp 0 and never above what is still due, cash applied =
// total − non-cash, cash tendered ≥ cash applied, change = tendered − cash applied. Display and validation only;
// the server recomputes everything and stays the source of truth.

import { formatMoney } from '@/lib/format';

export type PaymentMethod = { id: number; name: string; kind: 'cash' | 'noncash'; requiresReference: boolean };

export type CheckoutPayment =
    { payment_method_id: number; tendered: number } | { payment_method_id: number; amount: number; reference?: string };

/** One row of the dialog: a non-cash row owns an amount, the cash row owns what the customer handed over. */
export type PayRow = {
    key: number;
    methodId: number;
    /** Non-cash only; null while empty. */
    amount: number | null;
    /** Cash only; null while empty. */
    tendered: number | null;
    reference: string;
};

/** The server accepts at most five payment lines (CheckoutController). */
export const MAX_PAY_ROWS = 5;

const kindOf = (methods: PaymentMethod[], id: number) => methods.find((m) => m.id === id)?.kind ?? null;

export function cashRowOf(rows: PayRow[], methods: PaymentMethod[]): PayRow | null {
    return rows.find((r) => kindOf(methods, r.methodId) === 'cash') ?? null;
}

/** The sum of the non-cash amounts entered so far. */
export function nonCashTotal(rows: PayRow[], methods: PaymentMethod[]): number {
    return rows.reduce((sum, r) => sum + (kindOf(methods, r.methodId) === 'noncash' ? (r.amount ?? 0) : 0), 0);
}

export type Settlement = {
    /** Total minus the non-cash rows: what the cash row applies, or what is left when there is none. May be negative. */
    due: number;
    /** What still has to be paid: the cash shortfall, or the part not covered by non-cash rows; 0 when settled. */
    outstanding: number;
    /** Cash received minus the cash applied; 0 without a cash row. */
    change: number;
    /** Messages for a row (`key`), such as a non-cash amount above what is due. */
    rowErrors: Record<number, string>;
    /** The first thing that stops the payment, or null when the rows settle the total exactly. */
    reason: string | null;
};

export function settle(total: number, rows: PayRow[], methods: PaymentMethod[]): Settlement {
    const rowErrors: Record<number, string> = {};
    const reasons: string[] = [];

    if (rows.length === 0 || methods.length === 0) reasons.push('Belum ada metode pembayaran aktif.');

    let nonCash = 0;
    let cash: { row: PayRow; method: PaymentMethod } | undefined;
    for (const row of rows) {
        const method = methods.find((m) => m.id === row.methodId);
        if (!method) {
            reasons.push('Pilih metode pembayaran.');
            continue;
        }
        if (method.kind === 'cash') {
            if (cash) {
                rowErrors[row.key] = 'Tunai hanya boleh satu kali.';
                reasons.push(rowErrors[row.key]);
            } else cash = { row, method };
            continue;
        }
        if (row.amount === null || row.amount <= 0) {
            reasons.push('Isi jumlah pembayaran.');
            continue;
        }
        nonCash += row.amount;
        if (nonCash > total) {
            rowErrors[row.key] = 'Jumlah melebihi sisa tagihan.';
            reasons.push(rowErrors[row.key]);
        }
        if (method.requiresReference && row.reference.trim() === '') reasons.push('Isi nomor referensi pembayaran.');
    }

    const due = total - nonCash;
    let outstanding = Math.max(0, due);
    let change = 0;
    if (cash) {
        const received = cash.row.tendered ?? 0;
        outstanding = Math.max(0, due - received);
        change = due > 0 ? Math.max(0, received - due) : 0;
        if (due <= 0) reasons.push('Tagihan sudah lunas tanpa tunai.');
        else if (received < due) reasons.push(`Uang kurang ${formatMoney(due - received)}`);
        if (cash.method.requiresReference && cash.row.reference.trim() === '')
            reasons.push('Isi nomor referensi pembayaran.');
    } else if (outstanding > 0) {
        reasons.push(`Uang kurang ${formatMoney(outstanding)}`);
    }

    return { due, outstanding, change, rowErrors, reason: reasons[0] ?? null };
}

/** The first row of the dialog: cash when the outlet has it (the usual sale), else the first method. */
export function initialRows(total: number, methods: PaymentMethod[]): PayRow[] {
    const method = methods.find((m) => m.kind === 'cash') ?? methods[0];
    return method ? [newRow(1, method, total)] : [];
}

function newRow(key: number, method: PaymentMethod, amount: number | null): PayRow {
    return {
        key,
        methodId: method.id,
        amount: method.kind === 'noncash' ? amount : null,
        tendered: null,
        reference: '',
    };
}

/** The method "+ Tambah metode lain" offers: cash first while no row holds it, else a non-cash method; null when none is left. */
export function nextMethod(rows: PayRow[], methods: PaymentMethod[]): PaymentMethod | null {
    if (cashRowOf(rows, methods) === null) {
        const cash = methods.find((m) => m.kind === 'cash');
        if (cash) return cash;
    }
    return methods.find((m) => m.kind === 'noncash') ?? null;
}

/** PAY-ADD-METHOD (enable: amount still due > 0): there is something left to pay, a free row and a method for it. */
export function canAddRow(total: number, rows: PayRow[], methods: PaymentMethod[]): boolean {
    if (rows.length === 0 || rows.length >= MAX_PAY_ROWS || nextMethod(rows, methods) === null) return false;
    return total - nonCashTotal(rows, methods) > 0;
}

/**
 * A new row with the next method. A non-cash row starts at what is still due when no cash row will take the rest; next to a
 * cash row it starts empty, because the cash row applies whatever the non-cash rows leave.
 */
export function addRow(total: number, rows: PayRow[], methods: PaymentMethod[]): PayRow[] {
    const method = nextMethod(rows, methods);
    if (method === null || rows.length >= MAX_PAY_ROWS) return rows;
    const key = rows.reduce((max, r) => Math.max(max, r.key), 0) + 1;
    const remaining = Math.max(0, total - nonCashTotal(rows, methods));
    const cashTakesRest = cashRowOf(rows, methods) !== null;
    return [...rows, newRow(key, method, cashTakesRest ? null : remaining)];
}

/** PAY-REMOVE-METHOD: drops the row; a lone non-cash row left behind pays the whole total again (amounts recomputed). */
export function removeRow(total: number, rows: PayRow[], key: number, methods: PaymentMethod[]): PayRow[] {
    if (rows.length <= 1) return rows;
    const left = rows.filter((r) => r.key !== key);
    if (left.length === 1 && kindOf(methods, left[0].methodId) === 'noncash') return [{ ...left[0], amount: total }];
    return left;
}

/** PAY-METHOD on a row: the reference and the amounts of the other kind are dropped; a non-cash row takes what is due. */
export function setRowMethod(
    total: number,
    rows: PayRow[],
    key: number,
    method: PaymentMethod,
    methods: PaymentMethod[],
): PayRow[] {
    const others = rows.filter((r) => r.key !== key);
    const remaining = Math.max(0, total - nonCashTotal(others, methods));
    const cashElsewhere = cashRowOf(others, methods) !== null;
    return rows.map((r) =>
        r.key === key
            ? {
                  key,
                  methodId: method.id,
                  amount: method.kind === 'noncash' && !cashElsewhere ? remaining : null,
                  tendered: null,
                  reference: '',
              }
            : r,
    );
}

/** The `payments` of the checkout body. Call only when `settle().reason` is null. */
export function toPayments(rows: PayRow[], methods: PaymentMethod[]): CheckoutPayment[] {
    return rows.map((r): CheckoutPayment => {
        if (kindOf(methods, r.methodId) === 'cash') return { payment_method_id: r.methodId, tendered: r.tendered ?? 0 };
        const ref = r.reference.trim();
        return { payment_method_id: r.methodId, amount: r.amount ?? 0, ...(ref ? { reference: ref } : {}) };
    });
}
