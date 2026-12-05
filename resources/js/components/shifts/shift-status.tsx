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
export function Difference({ value }: { value: number | null }) {
    if (value === null) return <span className="text-muted-foreground">—</span>;
    if (value === 0) return <span>Cocok</span>;
    return (
        <span className={cn('font-medium', value < 0 ? 'text-destructive' : 'text-warning')}>
            {differenceWord(value)} {formatMoney(Math.abs(value))}
        </span>
    );
}
