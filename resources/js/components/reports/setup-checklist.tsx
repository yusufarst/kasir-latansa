import { Link } from '@inertiajs/react';
import { Check, ChevronRight } from 'lucide-react';
import { useSyncExternalStore } from 'react';

import { Panel } from '@/components/reports/panel';
import type { SetupItem } from '@/lib/reports';
import { deviceTestDone, loadSetupChecks, SETUP_KEY } from '@/lib/setup-checks';
import { cn } from '@/lib/utils';

function subscribeSetup(listener: () => void): () => void {
    window.addEventListener('storage', listener);
    return () => window.removeEventListener('storage', listener);
}

/**
 * HOME-SETUP (CAP-49, UXD-16): "Persiapan outlet" above the figures until every step the user can do is done. The
 * steps come from real data on the server; only the device test is read from this browser (lib/setup-checks).
 */
export function SetupChecklist({ items }: { items: SetupItem[] }) {
    // Read from this browser's storage; the raw string is the snapshot so React compares it by value.
    const raw = useSyncExternalStore(
        subscribeSetup,
        () => window.localStorage.getItem(SETUP_KEY) ?? '',
        () => '',
    );
    const device = deviceTestDone(loadSetupChecks({ getItem: () => raw || null }));

    const steps = items.map((i) => ({ ...i, done: i.key === 'device' ? device : i.done === true }));
    const done = steps.filter((s) => s.done).length;
    if (steps.length === 0 || done === steps.length) return null;

    return (
        <div className="mb-4" data-testid="setup-checklist">
            <Panel title="Persiapan outlet" badge={`${done} dari ${steps.length} selesai`}>
                <ul className="divide-y">
                    {steps.map((s) => (
                        <li key={s.key} data-testid="setup-item" data-key={s.key} data-done={s.done}>
                            <div className="flex min-h-14 items-center gap-3 px-4 py-2">
                                <span
                                    className={cn(
                                        'flex size-6 shrink-0 items-center justify-center rounded-full border',
                                        s.done && 'border-success bg-success text-primary-foreground',
                                    )}
                                    aria-hidden
                                >
                                    {s.done && <Check className="size-4" />}
                                </span>
                                <Link
                                    href={s.href}
                                    data-action="HOME-SETUP"
                                    className="flex min-h-11 min-w-0 flex-1 items-center gap-3 [@media(hover:hover)]:hover:text-primary"
                                >
                                    <span className="min-w-0 flex-1">
                                        <span className={cn('block font-medium', s.done && 'text-muted-foreground')}>
                                            {s.label}
                                            <span className="sr-only">{s.done ? ', selesai' : ', belum selesai'}</span>
                                        </span>
                                        {!s.done && (
                                            <span className="block text-sm text-muted-foreground">{s.hint}</span>
                                        )}
                                    </span>
                                    <ChevronRight className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                                </Link>
                                {s.extra && !s.done && (
                                    <Link
                                        href={s.extra.href}
                                        data-action="HOME-SETUP"
                                        className="inline-flex min-h-11 shrink-0 items-center text-sm text-primary underline underline-offset-4"
                                    >
                                        {s.extra.label}
                                    </Link>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            </Panel>
        </div>
    );
}
