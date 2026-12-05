import { Badge } from '@/components/ui/badge';
import { cn } from '@/lib/utils';

export type CountStatus = 'DRAFT' | 'POSTED' | 'CANCELLED';

const LABEL: Record<CountStatus, string> = { DRAFT: 'Draf', POSTED: 'Diposting', CANCELLED: 'Dibatalkan' };

/** The status of a stock count: Draf, Diposting or Dibatalkan (docs/04 §11). */
export function CountStatusBadge({ status }: { status: CountStatus }) {
    return (
        <Badge
            className={cn(
                'border-transparent',
                status === 'DRAFT' && 'bg-warning-tint text-warning',
                status === 'POSTED' && 'bg-success-tint text-success',
                status === 'CANCELLED' && 'bg-muted text-muted-foreground',
            )}
        >
            {LABEL[status]}
        </Badge>
    );
}
