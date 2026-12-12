// Quick registration (CAP-11, SCR-QREG, BR-32, R6): the pure rules behind the dialog on Kasir, Terima and Hitung, so
// the screens and the tests share them. The server decides everything again (CS-06); these only keep an obviously
// wrong form from being sent.

import { countedMilli, MAX_COUNT_MILLI } from '@/lib/counting';
import { formatMoney, formatQtyUnit } from '@/lib/format';
import { MAX_MONEY } from '@/lib/money';
import { parseQty, qtyToInput } from '@/lib/qty';

export type QregMode = 'new' | 'attach' | 'price';
/** The screen that opened the dialog: it decides which fields are required (docs/04 W-08). */
export type QregContext = 'pos' | 'receive' | 'count';

export const MAX_QTY_MILLI = MAX_COUNT_MILLI;
export const MAX_PRICE = MAX_MONEY;
export const NAME_MAX = 120;

export type QregUnit = { id: number; code: string; name: string; allowsDecimal: boolean };
export type QregCategory = { id: number; name: string };

export type QregForm = {
    name: string;
    unitId: number | null;
    categoryId: number | null;
    price: number | null;
    /** "Jumlah di toko sekarang" as typed (Kasir screen only). */
    qty: string;
};

export type QregErrors = Partial<Record<'name' | 'unit' | 'price' | 'qty' | 'product' | 'pack', string>>;

export type QregReply = {
    mode: QregMode;
    product_id: number;
    product_code: string;
    name: string;
    barcode: string | null;
    price: number;
    pack_id: number | null;
    number: string | null;
    catalog_version: number;
    replayed?: boolean;
};

/** The default of "Jumlah di toko sekarang": the pending multiplier, else 1 (docs/04 W-08). */
export function defaultQty(pendingMilli: number | null): string {
    return qtyToInput(pendingMilli !== null && pendingMilli >= 1000 ? pendingMilli : 1000);
}

/** Whether the user's own permissions cover the mode, so no approval is asked (mirrors QuickRegistration::direct). */
export function isDirect(can: (expression: string) => boolean, mode: QregMode, price: number | null): boolean {
    if (mode === 'attach') return can('products.manage');
    if (mode === 'price') return can('products.price');
    return can('products.manage') && (price === null || price === 0 || can('products.price'));
}

/** Contract labels of the submit button (QREG-NEW, QREG-ATTACH, QREG-PRICE); a Kasir's reads as the W-08 note says. */
export function submitLabel(mode: QregMode, direct: boolean): string {
    if (!direct) return 'Simpan (perlu persetujuan)';
    return mode === 'new' ? 'Simpan & tambahkan' : mode === 'attach' ? 'Tambahkan barcode' : 'Simpan harga';
}

export type QregBinds = {
    mode: QregMode;
    code: string;
    product_id: number | null;
    pack_id: number | null;
    name: string | null;
    unit_id: number | null;
    price: number | null;
    opening_qty_milli: number | null;
};

const num = (v: unknown): number | null => (typeof v === 'number' ? v : null);

/**
 * The binds of the products.quick_register approval (contracts/permissions.json), read from the request body exactly
 * as QuickRegistration::approvalBinds reads it: what this mode stores (price, opening quantity, name, unit, pack),
 * null for what it ignores. The approval backs only this content (GAP-010).
 */
export function approvalBinds(body: QregBody): QregBinds {
    const isNew = body.mode === 'new';
    return {
        mode: body.mode,
        code: body.code,
        product_id: isNew ? null : num(body.product_id),
        pack_id: body.mode === 'attach' ? num(body.pack_id) : null,
        name: isNew && typeof body.name === 'string' ? body.name : null,
        unit_id: isNew ? num(body.unit_id) : null,
        price: body.mode === 'attach' ? null : num(body.price),
        opening_qty_milli: isNew ? num(body.opening_qty_milli) : null,
    };
}

/** What the approver reads (SCR-APPROVAL): the barcode and what this mode stores, from the same binds. */
export function approvalSummary(
    binds: QregBinds,
    names: { product?: string | null; unit?: QregUnit | null; pack?: string | null },
): { rows: { label: string; value: string }[] } {
    const rows: { label: string; value: string }[] = [];
    if (binds.mode !== 'price') rows.push({ label: 'Barcode', value: binds.code });
    if (binds.mode === 'new') {
        rows.push({ label: 'Nama', value: binds.name ?? '—' });
        rows.push({ label: 'Satuan', value: names.unit?.name ?? '—' });
    } else {
        rows.push({ label: 'Produk', value: names.product ?? '—' });
    }
    if (binds.mode === 'attach') rows.push({ label: 'Kemasan', value: names.pack ?? 'Satuan dasar' });
    if (binds.mode !== 'attach')
        rows.push({ label: 'Harga jual', value: binds.price ? formatMoney(binds.price) : '—' });
    if (binds.opening_qty_milli !== null)
        rows.push({
            label: 'Jumlah di toko',
            value: formatQtyUnit(binds.opening_qty_milli, names.unit?.code ?? ''),
        });
    return { rows };
}

/** Opening quantity of the Kasir screen: ≥ 1, whole for whole-number units, at most 99.999. */
export function parseOpeningQty(text: string, allowsDecimal: boolean): number | null {
    const milli = countedMilli(text, allowsDecimal);
    return milli !== null && milli >= 1000 && milli <= MAX_QTY_MILLI ? milli : null;
}

/** QREG-NEW checks: name 1–120, a unit; on the Kasir screen the price (> 0) and Jumlah di toko sekarang (≥ 1). */
export function validateNew(form: QregForm, context: QregContext, unit: QregUnit | undefined): QregErrors {
    const errors: QregErrors = {};
    const name = form.name.trim();
    if (name === '') errors.name = 'Nama produk wajib diisi.';
    else if (name.length > NAME_MAX) errors.name = `Nama produk maksimal ${NAME_MAX} karakter.`;
    if (unit === undefined) errors.unit = 'Pilih satuan.';
    if (context === 'pos') {
        if (form.price === null || form.price < 1) errors.price = 'Harga jual wajib diisi.';
        if (unit !== undefined && parseOpeningQty(form.qty, unit.allowsDecimal) === null) {
            errors.qty =
                form.qty.trim() === '' || (parseQty(form.qty, true) ?? 0) < 1000
                    ? 'Jumlah di toko minimal 1.'
                    : 'Jumlah tidak valid.';
        }
    }
    if (form.price !== null && form.price > MAX_PRICE) errors.price = 'Harga jual tidak valid.';
    return errors;
}

/** QREG-PRICE: an integer price above zero. */
export function validatePrice(price: number | null): QregErrors {
    return price === null || price < 1 ? { price: 'Harga jual wajib diisi.' } : {};
}

export type QregBody = Record<string, unknown> & { mode: QregMode; context: QregContext; code: string };

export function newBody(
    code: string,
    context: QregContext,
    form: QregForm,
    unit: QregUnit,
    token: string | null,
): QregBody {
    return {
        mode: 'new',
        context,
        code,
        name: form.name.trim(),
        unit_id: unit.id,
        category_id: form.categoryId,
        price: form.price,
        ...(context === 'pos' ? { opening_qty_milli: parseOpeningQty(form.qty, unit.allowsDecimal) } : {}),
        ...(token ? { approval_token: token } : {}),
    };
}

export function attachBody(
    code: string,
    context: QregContext,
    productId: number,
    packId: number | null,
    token: string | null,
): QregBody {
    return {
        mode: 'attach',
        context,
        code,
        product_id: productId,
        pack_id: packId,
        ...(token ? { approval_token: token } : {}),
    };
}

export function priceBody(
    code: string,
    context: QregContext,
    productId: number,
    price: number,
    token: string | null,
): QregBody {
    return { mode: 'price', context, code, product_id: productId, price, ...(token ? { approval_token: token } : {}) };
}

/** Server field names (API) → the dialog's field keys. */
export function mapFields(fields: Record<string, unknown> | undefined): QregErrors & { code?: string } {
    const first = (v: unknown): string => String(Array.isArray(v) ? v[0] : v);
    const out: QregErrors & { code?: string } = {};
    for (const [k, v] of Object.entries(fields ?? {})) {
        if (k === 'name') out.name = first(v);
        else if (k === 'unit_id') out.unit = first(v);
        else if (k === 'price') out.price = first(v);
        else if (k === 'opening_qty_milli') out.qty = first(v);
        else if (k === 'product_id') out.product = first(v);
        else if (k === 'pack_id') out.pack = first(v);
        else if (k === 'code') out.code = first(v);
    }
    return out;
}

/** The toast after a success (contract: 'Produk didaftarkan.' and 'Barcode ditambahkan.'). */
export function successMessage(mode: QregMode): string {
    return mode === 'new' ? 'Produk didaftarkan.' : mode === 'attach' ? 'Barcode ditambahkan.' : 'Harga disimpan.';
}

/** The text of a registered line's pack: "Dus (12 pcs)". */
export function packLabel(name: string, factorMilli: number, unit: string): string {
    return `${name} (${qtyToInput(factorMilli)} ${unit})`;
}

/** The counted quantity of a one-line correction (BR-16): 0 or more, whole for whole-number units, at most 99.999. */
export function parseCounted(text: string, allowsDecimal: boolean): number | null {
    const milli = countedMilli(text, allowsDecimal);
    return milli !== null && milli <= MAX_QTY_MILLI ? milli : null;
}

/** "+3 pcs", "-2 pcs" or "tidak berubah" for the review line of the correction dialog. */
export function deltaText(delta: number, unit: string): string {
    if (delta === 0) return 'tidak berubah';
    return `${delta > 0 ? '+' : ''}${formatQtyUnit(delta, unit)}`;
}
