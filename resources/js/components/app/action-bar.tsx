import type { ReactNode } from 'react';

import { cn } from '@/lib/utils';

/**
 * Sticky action bar of task screens (COMMON-STANDARD §5.4): keeps totals and the primary commit visible,
 * respects the safe area; pair it with ActionBarSpacer so the last row stays visible.
 */
export function ActionBar({ children, className }: { children: ReactNode; className?: string }) {
    return (
        <div
            data-action-bar
            className={cn('pb-safe sticky bottom-0 z-20 border-t bg-background shadow-bar', className)}
        >
            <div className="flex items-center gap-3 px-4 py-3 md:px-6">{children}</div>
        </div>
    );
}
