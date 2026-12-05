import { CircleAlert, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';

import { Alert } from '@/components/ui/alert';
import { cn } from '@/lib/utils';

/** The banner of the stock entry screens (RC-01…RC-03): an error is announced at once, the rest politely. */
export function Banner({ tone, children }: { tone: 'warning' | 'error' | 'info'; children: ReactNode }) {
    return (
        <Alert
            role={tone === 'error' ? 'alert' : 'status'}
            className={cn(
                tone === 'error' && 'border-destructive/40 bg-destructive-tint text-destructive',
                tone === 'warning' && 'border-warning/40 bg-warning-tint text-warning',
                tone === 'info' && 'bg-muted text-foreground',
            )}
        >
            {tone === 'error' ? <CircleAlert aria-hidden /> : <TriangleAlert aria-hidden />}
            <div className="col-start-2 grid gap-2 text-sm font-medium">{children}</div>
        </Alert>
    );
}

/** The native select style of the stock screens. */
export const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-3 text-base text-foreground outline-none transition-[border-color] duration-[var(--dur-fast)] focus-visible:border-ring disabled:cursor-not-allowed disabled:opacity-70 pointer-coarse:h-11 md:text-sm';
