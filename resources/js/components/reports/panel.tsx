import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';

import { formatMoney } from '@/lib/format';
import { cn } from '@/lib/utils';

/** A Beranda panel: a bordered surface with a section title and an optional "more" link in its header. */
export function Panel({
    title,
    badge,
    more,
    children,
    className,
    testId,
}: {
    title: string;
    badge?: ReactNode;
    more?: { href: string; label: string; action: string } | null;
    children: ReactNode;
    className?: string;
    testId?: string;
}) {
    return (
        <section
            data-testid={testId}
            aria-label={title}
            className={cn('flex h-full flex-col rounded-lg border bg-background', className)}
        >
            <header className="flex min-h-12 items-center justify-between gap-3 px-4 pt-3 pb-1">
                <h2 className="text-title-section">
                    {title}
                    {badge && <span className="ml-2 text-sm font-normal text-muted-foreground">{badge}</span>}
                </h2>
                {more && (
                    <Link
                        href={more.href}
                        data-action={more.action}
                        className="inline-flex min-h-11 items-center gap-0.5 text-sm text-primary underline underline-offset-4"
                    >
                        {more.label}
                        <ChevronRight className="size-4" aria-hidden />
                    </Link>
                )}
            </header>
            <div className="flex-1 pb-2">{children}</div>
        </section>
    );
}

export function PanelNote({ children }: { children: ReactNode }) {
    return <p className="px-4 py-3 text-sm text-muted-foreground">{children}</p>;
}

/**
 * Breakdown rows (COMMON-STANDARD §6.3): a label, a single-hue inline bar and the figure, ending with the
 * total they add up to. No pie, no categorical palette. Bars compare the rows with the largest one.
 */
export function MixRows({
    rows,
    total,
    totalLabel,
    testId,
}: {
    rows: { key: string; label: string; amount: number }[];
    total: number;
    totalLabel: string;
    testId?: string;
}) {
    const peak = Math.max(1, ...rows.map((r) => r.amount));
    return (
        <ul data-testid={testId} className="px-4">
            {rows.map((r) => (
                <li key={r.key} className="py-1.5" data-testid="mix-row">
                    <div className="flex items-baseline justify-between gap-3 text-sm">
                        <span className="min-w-0 truncate">{r.label}</span>
                        <span className="tabular shrink-0 font-medium" data-testid="mix-amount">
                            {formatMoney(r.amount)}
                        </span>
                    </div>
                    <div aria-hidden className="mt-1 h-1.5 rounded-full bg-muted">
                        <div
                            className="h-full rounded-full bg-chart-1"
                            style={{ width: `${r.amount > 0 ? Math.max(2, (r.amount / peak) * 100) : 0}%` }}
                        />
                    </div>
                </li>
            ))}
            <li className="mt-1 flex items-baseline justify-between gap-3 border-t py-2 text-sm font-semibold">
                <span>{totalLabel}</span>
                <span className="tabular" data-testid="mix-total">
                    {formatMoney(total)}
                </span>
            </li>
        </ul>
    );
}
