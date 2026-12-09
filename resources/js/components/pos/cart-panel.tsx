import { ChevronUp, ShoppingCart, X } from 'lucide-react';
import type { ReactNode } from 'react';

import { ActionBar } from '@/components/app/action-bar';
import { CartLines } from '@/components/pos/cart-lines';
import { CartSummary, type DiscountView } from '@/components/pos/cart-summary';
import { Button } from '@/components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { formatMoney } from '@/lib/format';

type LinesProps = React.ComponentProps<typeof CartLines>;

/** What the totals block of the cart needs (CAP-22): the discount line, its buttons and the total after it. */
export type SummaryProps = {
    subtotal: number;
    discount: DiscountView | null;
    /** The "+ Diskon" button exists (KASIR_DISCOUNT on, pos.discount or an approval to ask for). */
    canDiscount: boolean;
    onDiscount: () => void;
    onRemoveDiscount: () => void;
};

export function ClearButton({ disabled, onClear }: { disabled: boolean; onClear: () => void }) {
    return (
        <Button type="button" variant="ghost" size="sm" data-action="POS-CLEAR" disabled={disabled} onClick={onClear}>
            Kosongkan
        </Button>
    );
}

function PayControl({ reason, onPay }: { reason: string | null; onPay: () => void }) {
    return (
        <div className="grid gap-1.5">
            <Button
                type="button"
                size="lg"
                data-action="POS-PAY"
                disabled={reason !== null}
                aria-describedby={reason ? 'pay-reason' : undefined}
                onClick={onPay}
                className="w-full"
            >
                Bayar
            </Button>
            {reason && (
                <p id="pay-reason" className="text-caption text-muted-foreground">
                    {reason}
                </p>
            )}
        </div>
    );
}

/** The cart column from 768 px (W-02). */
export function CartPanel({
    itemCount,
    total,
    summary,
    reason,
    locked,
    empty,
    lines,
    onClear,
    onPay,
    children,
}: {
    itemCount: number;
    total: number;
    summary: SummaryProps;
    reason: string | null;
    locked: boolean;
    empty: boolean;
    lines: LinesProps;
    onClear: () => void;
    onPay: () => void;
    children?: ReactNode;
}) {
    return (
        <>
            <div className="flex items-center justify-between gap-2 border-b px-4 py-2 md:px-3">
                <h2 className="text-title-section">
                    Keranjang <span className="font-normal text-muted-foreground">· {itemCount} barang</span>
                </h2>
                <ClearButton disabled={empty || locked} onClear={onClear} />
            </div>
            <div className="min-h-0 flex-1 overflow-y-auto">
                {children}
                {empty ? (
                    <p className="px-4 py-10 text-center text-sm text-muted-foreground">
                        Keranjang kosong. Scan barang pertama atau pilih dari daftar.
                    </p>
                ) : (
                    <CartLines {...lines} />
                )}
            </div>
            <div className="grid gap-3 border-t p-4 md:px-3">
                <CartSummary {...summary} total={total} empty={empty} locked={locked} />
                <PayControl reason={reason} onPay={onPay} />
            </div>
        </>
    );
}

/** The sticky bottom bar of phones (W-01): the cart button with the item count and total, and Bayar. */
export function PhoneBar({
    itemCount,
    total,
    reason,
    onOpenCart,
    onPay,
}: {
    itemCount: number;
    total: number;
    reason: string | null;
    onOpenCart: () => void;
    onPay: () => void;
}) {
    const empty = itemCount === 0;
    return (
        <ActionBar>
            <div className="grid min-w-0 flex-1 gap-0.5">
                <button
                    type="button"
                    data-action="POS-CART-SHEET"
                    disabled={empty}
                    onClick={onOpenCart}
                    className="inline-flex min-h-11 items-center gap-2 rounded-md text-left text-sm font-medium disabled:opacity-70"
                >
                    <ShoppingCart className="size-5 shrink-0" aria-hidden />
                    <span className="min-w-0 truncate">
                        {empty ? 'Keranjang kosong' : `${itemCount} barang · lihat keranjang`}
                    </span>
                    {!empty && <ChevronUp className="size-4 shrink-0" aria-hidden />}
                </button>
                <span className="text-figure tabular pl-7" data-testid="cart-total">
                    {formatMoney(total)}
                </span>
                {reason && !empty && (
                    <span id="pay-reason" className="text-caption pl-7 text-muted-foreground">
                        {reason}
                    </span>
                )}
            </div>
            <div className="grid w-32 shrink-0 gap-1">
                <Button
                    type="button"
                    size="lg"
                    data-action="POS-PAY"
                    disabled={reason !== null}
                    aria-describedby={reason && !empty ? 'pay-reason' : undefined}
                    onClick={onPay}
                >
                    Bayar
                </Button>
            </div>
        </ActionBar>
    );
}

/** The phone cart as a bottom sheet (POS-CART-SHEET): focus is trapped, Esc or the close control closes it. */
export function CartSheet({
    open,
    onOpenChange,
    itemCount,
    total,
    summary,
    locked,
    lines,
    scanIgnored,
    onClear,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    itemCount: number;
    total: number;
    summary: SummaryProps;
    locked: boolean;
    lines: LinesProps;
    scanIgnored: boolean;
    onClear: () => void;
}) {
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent
                side="bottom"
                hideClose
                className="flex max-h-[90dvh] flex-col"
                // "Urungkan" in a toast must not close the sheet it undoes a change in.
                onInteractOutside={(e) => {
                    if ((e.target as HTMLElement | null)?.closest('[data-sonner-toaster]')) e.preventDefault();
                }}
            >
                <SheetHeader className="flex-row items-center justify-between gap-2 border-b px-4 py-2">
                    <div className="min-w-0">
                        <SheetTitle>Keranjang · {itemCount} barang</SheetTitle>
                        <SheetDescription className="sr-only">
                            Ubah jumlah atau hapus barang di keranjang.
                        </SheetDescription>
                    </div>
                    <div className="flex items-center gap-1">
                        <ClearButton disabled={locked} onClear={onClear} />
                        <button
                            type="button"
                            data-action="POS-CART-SHEET"
                            aria-label="Tutup keranjang"
                            onClick={() => onOpenChange(false)}
                            className="inline-flex size-11 items-center justify-center rounded-md [@media(hover:hover)]:hover:bg-accent"
                        >
                            <X className="size-5" aria-hidden />
                        </button>
                    </div>
                </SheetHeader>
                <div className="min-h-0 flex-1 overflow-y-auto">
                    {scanIgnored && (
                        <p role="status" className="px-4 pt-3 text-sm text-warning">
                            Scan diabaikan. Selesaikan atau tutup jendela ini dulu.
                        </p>
                    )}
                    <CartLines {...lines} />
                </div>
                <div className="pb-safe border-t p-4">
                    <CartSummary {...summary} total={total} empty={false} locked={locked} />
                </div>
            </SheetContent>
        </Sheet>
    );
}
