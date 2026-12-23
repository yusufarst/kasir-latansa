import { Link } from '@inertiajs/react';
import { ChevronRight, CircleAlert, CircleCheck } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Skeleton } from '@/components/ui/skeleton';
import { formatDateTimeCompact, formatMoney, formatTime } from '@/lib/format';
import { queueHref } from '@/lib/report-links';
import { backupWarningText, type OpenShift, type Queue, queueText } from '@/lib/reports';
import { differenceWord } from '@/lib/shift';
import { cn } from '@/lib/utils';
import { show as shiftShow } from '@/routes/shifts';

/** True once `flag` has stayed on for `ms` (loading skeletons appear only after 300 ms, COMMON-STANDARD §5.4). */
export function useDelayed(flag: boolean, ms = 300): boolean {
    const [late, setLate] = useState(false);
    useEffect(() => {
        if (!flag) return;
        const t = window.setTimeout(() => setLate(true), ms);
        return () => {
            window.clearTimeout(t);
            setLate(false);
        };
    }, [flag, ms]);
    return flag && late;
}

/** One attention item or work queue: the contract label with its count in bold, opening the list it counts. */
export function QueueRow({ queue, tile = false }: { queue: Queue; tile?: boolean }) {
    const { before, n, after } = queueText(queue);
    const href = queueHref(queue.route, queue.params);
    const body = (
        <>
            <CircleAlert className="size-4 shrink-0 text-warning" aria-hidden />
            <span className="min-w-0 flex-1">
                <span className="block">
                    {before}
                    {n !== null && <strong className="tabular font-semibold">{n}</strong>}
                    {after}
                </span>
                {queue.id === 'HOME-ATTN-CASH' && queue.total !== undefined && queue.total !== 0 && (
                    <span className="tabular block text-sm text-muted-foreground">
                        Total {differenceWord(queue.total).toLowerCase()} {formatMoney(Math.abs(queue.total))}
                    </span>
                )}
                {queue.id === 'HOME-ATTN-CASH' && queue.recounted !== undefined && queue.recounted > 0 && (
                    <span className="tabular block text-sm text-muted-foreground">
                        {queue.recounted} dihitung ulang setelah hitungan pertama tidak cocok
                    </span>
                )}
                {queue.id === 'HOME-ATTN-BACKUP' && queue.warnings && queue.warnings.length > 0 && (
                    <span className="block text-sm text-muted-foreground" data-testid="backup-warnings">
                        {queue.warnings.map(backupWarningText).join(' · ')}
                    </span>
                )}
                {queue.id === 'HOME-ATTN-COUNT' && queue.count > 1 && (
                    <span className="tabular block text-sm text-muted-foreground">{queue.count} lembar hitung</span>
                )}
            </span>
        </>
    );
    const cls = cn('flex min-h-14 items-center gap-3 px-4 py-2', tile && 'lg:min-h-20 lg:rounded-lg lg:border');
    return (
        <li data-testid="queue-item" data-id={queue.id} data-count={queue.count}>
            {href ? (
                <Link
                    href={href}
                    data-action={queue.id}
                    className={cn(cls, '[@media(hover:hover)]:hover:bg-accent/60')}
                >
                    {body}
                    <ChevronRight className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                </Link>
            ) : (
                <div className={cls}>{body}</div>
            )}
        </li>
    );
}

export function AllDone({ children }: { children: ReactNode }) {
    return (
        <div className="flex items-center gap-3 px-4 py-4 text-sm" data-testid="all-done">
            <CircleCheck className="size-5 shrink-0 text-success" aria-hidden />
            <span>{children}</span>
        </div>
    );
}

/** Shift berjalan (HOME-OPEN-SHIFT): each open or waiting shift; the cash it should hold only after its count (BR-09). */
export function OpenShiftRows({ shifts, linked }: { shifts: OpenShift[]; linked: boolean }) {
    if (shifts.length === 0)
        return <p className="px-4 py-3 text-sm text-muted-foreground">Tidak ada shift berjalan.</p>;
    return (
        <ul className="divide-y" data-testid="open-shifts">
            {shifts.map((s) => {
                const body = (
                    <span className="min-w-0 flex-1">
                        <span className="block">
                            {s.outlet ? `${s.outlet} · ` : ''}Shift {s.id} · {s.cashier} sejak {formatTime(s.openedAt)}
                            {s.status === 'COUNTED' && (
                                <Badge className="ml-2 border-transparent bg-warning-tint text-warning">
                                    Menunggu tutup
                                </Badge>
                            )}
                        </span>
                        <span className="tabular block text-sm text-muted-foreground" data-testid="shift-expected">
                            {s.expectedCash === null
                                ? 'Kas seharusnya tampil setelah kas shift ini dihitung.'
                                : `Kas seharusnya ${formatMoney(s.expectedCash)}`}
                        </span>
                    </span>
                );
                return (
                    <li key={s.id}>
                        {linked ? (
                            <Link
                                href={shiftShow.url({ shift: s.id })}
                                data-action="HOME-OPEN-SHIFT"
                                className="flex min-h-14 items-center gap-3 px-4 py-2 [@media(hover:hover)]:hover:bg-accent/60"
                            >
                                {body}
                                <ChevronRight className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                            </Link>
                        ) : (
                            <div className="flex min-h-14 items-center gap-3 px-4 py-2">{body}</div>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}

export function RecentTime({ at }: { at: string }) {
    return <>{formatDateTimeCompact(at)}</>;
}

/** Skeleton of the executive Beranda while a period loads (COMMON-STANDARD §5.4). */
export function HomeSkeleton() {
    return (
        <div
            aria-busy="true"
            aria-label="Memuat"
            data-testid="home-skeleton"
            className="grid grid-cols-1 gap-4 lg:grid-cols-12"
        >
            <Skeleton className="h-40 lg:col-span-12" />
            <Skeleton className="h-72 lg:col-span-7" />
            <Skeleton className="h-72 lg:col-span-5" />
            <Skeleton className="h-56 lg:col-span-6" />
            <Skeleton className="h-56 lg:col-span-6" />
        </div>
    );
}
