import { Badge } from '@/components/ui/badge';
import { formatMoney } from '@/lib/format';
import { differenceWord, STATUS_LABEL } from '@/lib/shift';
import { cn } from '@/lib/utils';

export type ShiftStatus = 'OPEN' | 'COUNTED' | 'CLOSED';

export function StatusBadge({ status }: { status: ShiftStatus }) {
    const tone =
        status === 'OPEN'
            ? 'bg-success-tint text-success'
            : status === 'COUNTED'
              ? 'bg-warning-tint text-warning'
              : 'bg-muted text-muted-foreground';
    return <Badge className={cn('border-transparent', tone)}>{STATUS_LABEL[status]}</Badge>;
}

/** A difference as words and a figure, never colour alone (UXD-17). */
/**
 * The difference of a shift. `first` is the first count's difference of a shift recounted after a first count that
 * did not match (KASIR-GAP-009): a recount never hides it.
 */
export function Difference({ value, first = null }: { value: number | null; first?: number | null }) {
    if (value === null) return <span className="text-muted-foreground">—</span>;
    const final =
        value === 0 ? (
            <span>Cocok</span>
        ) : (
            <span className={cn('font-medium', value < 0 ? 'text-destructive' : 'text-warning')}>
                {differenceWord(value)} {formatMoney(Math.abs(value))}
            </span>
        );
    if (first === null) return final;

    return (
        <span className="inline-flex flex-col items-end" data-testid="shift-first-difference">
            {final}
            <span className="text-xs text-muted-foreground">
                Dihitung ulang · pertama {differenceWord(first).toLowerCase()} {formatMoney(Math.abs(first))}
            </span>
        </span>
    );
}
