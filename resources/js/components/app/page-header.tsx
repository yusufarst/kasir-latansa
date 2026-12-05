import type { ReactNode } from 'react';

import { cn } from '@/lib/utils';

/**
 * Page header inside the panel (COMMON-STANDARD §5.3): the h1, a muted context line and the page
 * actions, at most one of them primary. No bell, help or avatar.
 */
export function PageHeader({
    title,
    context,
    actions,
    className,
}: {
    title: string;
    context?: ReactNode;
    actions?: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('flex flex-wrap items-start justify-between gap-x-4 gap-y-3 pb-4 md:pb-6', className)}>
            <div className="min-w-0">
                <h1 className="text-title-page">{title}</h1>
                {context && <div className="mt-0.5 text-sm text-muted-foreground">{context}</div>}
            </div>
            {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
        </div>
    );
}

/** Page padding: 16 px phone, 24 px from 768 px, 32 px from 1280 px (COMMON-STANDARD §6.6). */
export function PageBody({
    children,
    className,
    width,
}: {
    children: ReactNode;
    className?: string;
    width?: 'form' | 'task' | 'reading' | 'full';
}) {
    return (
        <div
            className={cn(
                'px-4 py-4 md:px-6 md:py-6 xl:px-8 xl:py-8',
                width === 'form' && 'max-w-[640px]',
                width === 'task' && 'max-w-[720px]',
                width === 'reading' && 'max-w-[960px]',
                className,
            )}
        >
            {children}
        </div>
    );
}
