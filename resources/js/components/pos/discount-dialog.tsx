import { useState } from 'react';

import { type Approver, ApprovalDialog } from '@/components/approvals/approval-dialog';
import { Field } from '@/components/app/field';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { MoneyInput } from '@/components/pos/money-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    approvalBinds,
    approvalSummary,
    type BoundLine,
    type CartDiscount,
    checkInput,
    type DiscountType,
    resolveInput,
} from '@/lib/discount';
import { formatMoney } from '@/lib/format';
import { cn } from '@/lib/utils';

const TYPES: { type: DiscountType; text: string; label: string }[] = [
    { type: 'amount', text: 'Rp', label: 'Rp (rupiah)' },
    { type: 'percent', text: '%', label: '% (persen)' },
];

/**
 * SCR-POS-DISCOUNT (W-01, J-06, BR-04): Rp or %, a live preview of the discount and the new total, then Terapkan.
 * A holder of pos.discount sets the discount at once; a Kasir goes on to the approval dialog (SCR-APPROVAL) and the
 * discount carries the single-use token it returns. Rendered only while it is open, so every use starts fresh.
 */
export function DiscountDialog({
    subtotal,
    lines,
    direct,
    approvers,
    scanIgnored,
    onApply,
    onClose,
}: {
    subtotal: number;
    /** The cart as the checkout sends it: a Kasir's approval is bound to it. */
    lines: BoundLine[];
    /** The user holds pos.discount: no approval is asked. */
    direct: boolean;
    approvers: Approver[];
    scanIgnored: boolean;
    onApply: (discount: CartDiscount) => void;
    onClose: () => void;
}) {
    const [type, setType] = useState<DiscountType>('amount');
    const [amountValue, setAmountValue] = useState<number | null>(null);
    const [percentText, setPercentText] = useState('');
    const [stage, setStage] = useState<'form' | 'approve'>('form');

    const check = checkInput(subtotal, type, amountValue, percentText);
    const value = resolveInput(type, amountValue, percentText);

    const apply = () => {
        if (!check.ok || value === null) return;
        if (direct) onApply({ type, value, token: null, approver: null });
        else setStage('approve');
    };

    if (stage === 'approve' && check.ok && value !== null) {
        return (
            <ApprovalDialog
                action="pos.discount"
                binds={approvalBinds({ type, value }, lines)}
                summary={approvalSummary({ type, value }, subtotal, lines.length)}
                approvers={approvers}
                onBack={() => setStage('form')}
                onApproved={(approved) => onApply({ type, value, token: approved.token, approver: approved.approver })}
            />
        );
    }

    const footer = (
        <>
            <Button type="button" variant="outline" size="lg" data-action="DISC-BACK" onClick={onClose}>
                Kembali
            </Button>
            <Button
                type="button"
                size="lg"
                data-action="DISC-APPLY"
                disabled={!check.ok}
                onClick={apply}
                className="w-full md:w-auto"
            >
                Terapkan
            </Button>
        </>
    );

    return (
        <ResponsiveDialog
            open
            onOpenChange={(next) => !next && onClose()}
            title="Diskon"
            description={
                direct
                    ? 'Diskon dihitung dari subtotal.'
                    : 'Diskon dihitung dari subtotal dan perlu persetujuan Admin Operasional atau Owner.'
            }
            footer={footer}
        >
            <div className="grid gap-4 pt-1">
                <div className="flex items-baseline justify-between gap-3">
                    <span className="text-sm text-muted-foreground">Subtotal</span>
                    <span className="text-figure tabular" data-testid="disc-subtotal">
                        {formatMoney(subtotal)}
                    </span>
                </div>

                <div role="radiogroup" aria-label="Jenis diskon" className="flex gap-2">
                    {TYPES.map((t) => (
                        <button
                            key={t.type}
                            type="button"
                            role="radio"
                            aria-checked={t.type === type}
                            aria-label={t.label}
                            data-action="DISC-APPLY"
                            onClick={() => setType(t.type)}
                            className={cn(
                                'inline-flex min-h-11 min-w-16 items-center justify-center rounded-full border px-4 text-sm font-medium transition-[background-color,border-color,color] duration-[var(--dur-fast)] md:min-h-9',
                                t.type === type
                                    ? 'border-primary bg-primary text-primary-foreground'
                                    : 'border-input bg-background [@media(hover:hover)]:hover:bg-accent',
                            )}
                        >
                            {t.text}
                        </button>
                    ))}
                </div>

                <Field
                    label="Nilai diskon"
                    error={check.ok ? undefined : (check.error ?? undefined)}
                    helper={type === 'percent' ? 'Boleh dengan 2 desimal, misalnya 12,5.' : undefined}
                >
                    {type === 'amount' ? (
                        <MoneyInput
                            name="discount"
                            data-action="DISC-APPLY"
                            amount={amountValue}
                            onAmount={setAmountValue}
                            onKeyDown={(e) => e.key === 'Enter' && (e.preventDefault(), apply())}
                            maxLength={13}
                            autoFocus
                        />
                    ) : (
                        <Input
                            name="discount"
                            data-action="DISC-APPLY"
                            inputMode="decimal"
                            autoComplete="off"
                            value={percentText}
                            onChange={(e) => setPercentText(e.target.value.replace(/[^\d.,]/g, '').slice(0, 6))}
                            onKeyDown={(e) => e.key === 'Enter' && (e.preventDefault(), apply())}
                            autoFocus
                        />
                    )}
                </Field>

                <dl
                    aria-live="polite"
                    className="grid gap-1 rounded-lg bg-muted p-3 text-sm"
                    data-testid="disc-preview"
                >
                    <div className="flex items-baseline justify-between gap-3">
                        <dt className="text-muted-foreground">Diskon</dt>
                        <dd className="tabular" data-testid="disc-preview-amount">
                            {check.ok ? `-${formatMoney(check.amount)}` : formatMoney(0)}
                        </dd>
                    </div>
                    <div className="flex items-baseline justify-between gap-3 font-semibold">
                        <dt>Total</dt>
                        <dd className="tabular" data-testid="disc-preview-total">
                            {formatMoney(check.ok ? check.total : subtotal)}
                        </dd>
                    </div>
                </dl>

                {scanIgnored && (
                    <p role="status" className="text-sm text-warning">
                        Scan diabaikan. Selesaikan atau tutup jendela ini dulu.
                    </p>
                )}
            </div>
        </ResponsiveDialog>
    );
}
