// CAP-22 (VS13): lib/discount.ts mirrors App\Support\Sales\Checkout for BR-04, and the device draft carries the discount.
import { describe, expect, it } from 'vitest';

import { parseDraft, serializeDraft } from '@/lib/cart';
import { formatMoney } from '@/lib/format';
import { bindsSignature } from '@/components/approvals/approval-dialog';
import {
    approvalBinds,
    approvalSummary,
    type CartDiscount,
    checkDiscount,
    checkInput,
    DISCOUNT_ERRORS,
    discountAmount,
    discountOf,
    discountProblem,
    netTotal,
    parseDiscount,
    parsePercent,
    percentLabel,
    percentToInput,
    toCheckoutDiscount,
} from '@/lib/discount';
import { allocate } from '@/lib/money';

const UUID = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';
const pct = (value: number, token: string | null = null): CartDiscount => ({
    type: 'percent',
    value,
    token,
    approver: token ? 'Sari' : null,
});
const rp = (value: number): CartDiscount => ({ type: 'amount', value, token: null, approver: null });

describe('percentages in basis points', () => {
    it.each([
        ['10', 1000],
        ['12,5', 1250],
        ['12.5', 1250],
        ['33,33', 3333],
        ['0,05', 5],
        ['0', 0],
        ['100', 10000],
        ['100,00', 10000],
        [' 7 ', 700],
        ['150', 15000],
    ])('parsePercent(%j) = %j', (input, bp) => {
        expect(parsePercent(input)).toBe(bp);
    });

    it.each(['', ' ', 'abc', '1,234', '12,', ',5', '1000', '-5', '1e2', '1,2,3'])(
        'parsePercent(%j) is not a percentage',
        (input) => {
            expect(parsePercent(input)).toBeNull();
        },
    );

    it('writes basis points back as an editable value and a label', () => {
        expect([1250, 1000, 3333, 5, 10000, 50].map(percentToInput)).toEqual([
            '12,5',
            '10',
            '33,33',
            '0,05',
            '100',
            '0,5',
        ]);
        for (const bp of [1, 5, 50, 999, 1250, 3333, 9999, 10000]) expect(parsePercent(percentToInput(bp))).toBe(bp);
        expect(percentLabel(1250)).toBe('12,5%');
    });
});

describe('BR-04 amounts and allocation', () => {
    it('example A: 10 % of 100.000 is 10.000 and splits 6.000 / 4.000', () => {
        const amount = discountAmount(100_000, 'percent', 1000);
        expect(amount).toBe(10_000);
        expect(allocate(amount, [60_000, 40_000])).toEqual([6_000, 4_000]);
    });

    it('example B: Rp 1.000 over three lines of 10.000 is 334, 333, 333', () => {
        const amount = discountAmount(30_000, 'amount', 1_000);
        expect(allocate(amount, [10_000, 10_000, 10_000])).toEqual([334, 333, 333]);
    });

    it('example C: 12,5 % of 99.999 is 12.499,875 and rounds to 12.500', () => {
        expect(discountAmount(99_999, 'percent', 1250)).toBe(12_500);
    });

    it('rounds half up and keeps two decimals exact', () => {
        expect(discountAmount(52_000, 'percent', 3333)).toBe(17_332); // 17.331,6
        expect(discountAmount(52_000, 'percent', 50)).toBe(260);
        expect(discountAmount(15, 'percent', 5000)).toBe(8); // 7,5
        expect(allocate(12_500, [33_333, 33_333, 33_333])).toEqual([4_167, 4_167, 4_166]);
    });
});

describe('checkDiscount', () => {
    it('says nothing while the field is empty', () => {
        expect(checkDiscount(20_000, 'amount', null)).toEqual({ ok: false, error: null });
    });

    it('returns the discount and the new total', () => {
        expect(checkDiscount(20_000, 'percent', 1500)).toEqual({ ok: true, amount: 3_000, total: 17_000 });
        expect(checkDiscount(20_000, 'amount', 19_999)).toEqual({ ok: true, amount: 19_999, total: 1 });
    });

    it('refuses what the server refuses', () => {
        expect(checkDiscount(20_000, 'amount', 20_001)).toEqual({ ok: false, error: DISCOUNT_ERRORS.tooHigh });
        expect(checkDiscount(20_000, 'percent', 10_001)).toEqual({ ok: false, error: DISCOUNT_ERRORS.tooHigh });
        expect(checkDiscount(20_000, 'amount', 20_000)).toEqual({ ok: false, error: DISCOUNT_ERRORS.wholeTotal });
        expect(checkDiscount(20_000, 'percent', 10_000)).toEqual({ ok: false, error: DISCOUNT_ERRORS.wholeTotal });
        expect(checkDiscount(20_000, 'amount', 0)).toEqual({ ok: false, error: DISCOUNT_ERRORS.tooLow });
        expect(checkDiscount(1_000, 'percent', 1)).toEqual({ ok: false, error: DISCOUNT_ERRORS.tooLow }); // 0,01 % of 1.000 rounds to 0
        expect(checkDiscount(20_000, 'amount', 1_000_000_000)).toEqual({ ok: false, error: DISCOUNT_ERRORS.tooHigh });
    });

    it('reads the typed fields: a malformed percentage is said so, an empty one is not', () => {
        expect(checkInput(20_000, 'percent', null, '1,234')).toEqual({
            ok: false,
            error: DISCOUNT_ERRORS.percentFormat,
        });
        expect(checkInput(20_000, 'percent', null, '')).toEqual({ ok: false, error: null });
        expect(checkInput(20_000, 'percent', 5_000, '12,5')).toEqual({ ok: true, amount: 2_500, total: 17_500 });
        expect(checkInput(20_000, 'amount', 2_500, 'abc')).toEqual({ ok: true, amount: 2_500, total: 17_500 });
    });
});

describe('the cart summary', () => {
    it('has no discount, a valid one, or one the cart outgrew', () => {
        expect([netTotal(23_000, null), discountOf(23_000, null), discountProblem(23_000, null)]).toEqual([
            23_000,
            0,
            null,
        ]);
        expect([
            netTotal(23_000, rp(1_500)),
            discountOf(23_000, rp(1_500)),
            discountProblem(23_000, rp(1_500)),
        ]).toEqual([21_500, 1_500, null]);
        expect(discountOf(23_000, pct(1000))).toBe(2_300);
        // Lines were removed: Rp 5.000 off a Rp 4.500 cart no longer holds, and the cart is priced without it.
        expect(discountProblem(4_500, rp(5_000))).toBe(DISCOUNT_ERRORS.tooHigh);
        expect([netTotal(4_500, rp(5_000)), discountOf(4_500, rp(5_000))]).toEqual([4_500, 0]);
        expect(discountProblem(5_000, rp(5_000))).toBe(DISCOUNT_ERRORS.wholeTotal);
    });

    it('sends the type and value, and the token only for an approved discount', () => {
        expect(toCheckoutDiscount(null)).toEqual({});
        expect(toCheckoutDiscount(rp(1_000))).toEqual({ discount: { type: 'amount', value: 1_000 } });
        expect(toCheckoutDiscount(pct(1250, 'tok'))).toEqual({
            discount: { type: 'percent', value: 1250 },
            approval_token: 'tok',
        });
    });

    it('binds the approval to the discount and to the cart it is given for (GAP-004)', () => {
        const lines = [
            { product_id: 3, qty_milli: 2000, expected_price: 5_000 },
            { product_id: 1, qty_milli: 1000, expected_price: 12_000 },
        ];
        expect(approvalBinds(pct(1250), lines)).toEqual({ discount_type: 'percent', discount_value: 1250, lines });
        const same = bindsSignature(approvalBinds(pct(1250), [...lines].reverse()));
        expect(same).toBe(bindsSignature(approvalBinds(pct(1250), lines)));
        // Another quantity, another price shown or another discount is another content.
        const other = [{ ...lines[0], qty_milli: 3000 }, lines[1]];
        expect(bindsSignature(approvalBinds(pct(1250), other))).not.toBe(same);
        expect(bindsSignature(approvalBinds(pct(1250), [{ ...lines[0], expected_price: 4_000 }, lines[1]]))).not.toBe(
            same,
        );
        expect(bindsSignature(approvalBinds(pct(1500), lines))).not.toBe(same);
    });

    it('shows the approver the discount and the totals it is given for (GAP-020)', () => {
        expect(approvalSummary(pct(1000), 22_000, 2).rows).toEqual([
            { label: 'Diskon', value: `10% = ${formatMoney(2_200)}` },
            { label: 'Subtotal', value: `${formatMoney(22_000)} (2 baris)` },
            { label: 'Total setelah diskon', value: formatMoney(19_800) },
        ]);
        expect(approvalSummary(rp(5_000), 22_000, 1).rows[0]).toEqual({ label: 'Diskon', value: formatMoney(5_000) });
    });

    it('keeps the cart signature of an approval in the device draft', () => {
        const raw = serializeDraft({
            lines: [{ productId: 1, qtyMilli: 1000 }],
            uuid: null,
            discount: { ...pct(1000, 'tok'), bound: 'sig' },
        });
        expect(parseDraft(raw).discount?.bound).toBe('sig');
    });
});

describe('the device draft carries the discount', () => {
    const lines = [{ productId: 1, qtyMilli: 2000 }];

    it('round-trips a discount with its approval', () => {
        const draft = { lines, uuid: UUID, discount: pct(1000, 'tok') };
        expect(parseDraft(serializeDraft(draft))).toEqual(draft);
        expect(parseDraft(serializeDraft({ lines, uuid: null }))).toEqual({ lines, uuid: null });
    });

    it('drops a discount without lines or with a malformed shape', () => {
        expect(parseDraft(serializeDraft({ lines: [], uuid: null, discount: rp(1_000) }))).toEqual({
            lines: [],
            uuid: null,
        });
        for (const bad of [
            { type: 'rupiah', value: 5 },
            { type: 'amount', value: 0 },
            { type: 'amount', value: 1.5 },
            { type: 'amount' },
            'x',
            null,
        ]) {
            expect(parseDraft(JSON.stringify({ lines, uuid: null, discount: bad }))).toEqual({ lines, uuid: null });
        }
    });

    it('keeps only what the token and approver may be', () => {
        expect(parseDiscount({ type: 'amount', value: 500, token: 7, approver: ['x'] })).toEqual({
            type: 'amount',
            value: 500,
            token: null,
            approver: null,
        });
        expect(parseDiscount({ type: 'amount', value: 500, token: 'a'.repeat(129), approver: '' })).toEqual({
            type: 'amount',
            value: 500,
            token: null,
            approver: null,
        });
    });
});
