import { formatMoney } from '@/lib/format';
import { Button } from '@/components/ui/button';
import { type DiscountType, percentLabel } from '@/lib/discount';

/** The discount of the cart as the summary shows it. */
export type DiscountView = {
    type: DiscountType;
    /** Rupiah for `amount`, basis points for `percent`. */
    value: number;
    /** The amount taken off (0 while the discount no longer holds). */
    amount: number;
    /** "Diskon (disetujui {nama})" when an approver backed it. */
    approver: string | null;
    /** Why the discount no longer holds after the cart changed (BR-04), else null. */
    problem: string | null;
    /** A Kasir's approval was dropped (expired or refused): it is asked again at payment. */
    needsApproval: boolean;
};

/**
 * The totals block of the cart (W-01, W-02): the Total, and with CAP-22 the "+ Diskon" button or, once a discount is
 * applied, Subtotal, the discount line with "Hapus diskon" and the Total after it. Shared by the desktop column and the phone sheet.
 */
export function CartSummary({
    subtotal,
    total,
    discount,
    canDiscount,
    empty,
    locked,
    onDiscount,
    onRemoveDiscount,
}: {
    subtotal: number;
    total: number;
    discount: DiscountView | null;
    canDiscount: boolean;
    empty: boolean;
    locked: boolean;
    onDiscount: () => void;
    onRemoveDiscount: () => void;
}) {
    return (
        <div className="grid gap-2">
            {discount && (
                <>
                    <div className="flex items-baseline justify-between gap-3 text-sm">
                        <span className="text-muted-foreground">Subtotal</span>
                        <span className="tabular" data-testid="cart-subtotal">
                            {formatMoney(subtotal)}
                        </span>
                    </div>
                    <div className="grid gap-1">
                        <div className="flex items-baseline justify-between gap-3 text-sm">
                            <span className="min-w-0 text-muted-foreground" data-testid="cart-discount-label">
                                {discount.approver ? `Diskon (disetujui ${discount.approver})` : 'Diskon'}
                            </span>
                            <span className="tabular shrink-0" data-testid="cart-discount">
                                {discount.amount > 0 ? `-${formatMoney(discount.amount)}` : formatMoney(0)}
                            </span>
                        </div>
                        <div className="flex items-center justify-between gap-2">
                            <span className="text-caption text-muted-foreground">
                                {discount.type === 'percent' ? percentLabel(discount.value) : ''}
                            </span>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                data-action="POS-DISCOUNT-REMOVE"
                                disabled={locked}
                                onClick={onRemoveDiscount}
                            >
                                Hapus diskon
                            </Button>
                        </div>
                        {discount.problem && (
                            <p role="alert" className="text-caption font-medium text-destructive">
                                {discount.problem} Hapus diskon atau pasang lagi.
                            </p>
                        )}
                        {!discount.problem && discount.needsApproval && (
                            <p role="status" className="text-caption text-warning">
                                Persetujuan diskon diminta lagi saat bayar.
                            </p>
                        )}
                    </div>
                </>
            )}
            {!discount && canDiscount && (
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    data-action="POS-DISCOUNT"
                    disabled={empty || locked}
                    onClick={onDiscount}
                    className="w-fit"
                >
                    + Diskon
                </Button>
            )}
            <div className="flex items-baseline justify-between gap-3">
                <span className="text-sm text-muted-foreground">Total</span>
                <span className="text-figure tabular" data-testid="cart-total">
                    {formatMoney(total)}
                </span>
            </div>
        </div>
    );
}
