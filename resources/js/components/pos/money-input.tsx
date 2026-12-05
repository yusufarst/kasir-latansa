import { type ComponentProps, forwardRef } from 'react';

import { Input } from '@/components/ui/input';
import { cn } from '@/lib/utils';

const groupFmt = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });

/** Digits of the field as an integer rupiah amount; null when empty. */
export function digitsToAmount(text: string): number | null {
    const digits = text.replace(/\D/g, '');
    if (digits === '') return null;
    const n = Number(digits.slice(0, 10));
    return Number.isSafeInteger(n) ? n : null;
}

export function amountToText(amount: number | null): string {
    return amount === null ? '' : groupFmt.format(amount);
}

/** A rupiah field: "Rp" prefix, thousand separators while typing, integer only (BR-01). */
export const MoneyInput = forwardRef<
    HTMLInputElement,
    Omit<ComponentProps<typeof Input>, 'value' | 'onChange' | 'type'> & {
        amount: number | null;
        onAmount: (amount: number | null) => void;
    }
>(function MoneyInput({ amount, onAmount, className, ...props }, ref) {
    return (
        <div className="relative">
            <span
                aria-hidden
                className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-sm text-muted-foreground"
            >
                Rp
            </span>
            <Input
                ref={ref}
                inputMode="numeric"
                autoComplete="off"
                value={amountToText(amount)}
                onChange={(e) => onAmount(digitsToAmount(e.target.value))}
                className={cn('tabular pl-9', className)}
                {...props}
            />
        </div>
    );
});
