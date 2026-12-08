import { Head } from '@inertiajs/react';
import { CircleAlert } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

import { BrandLockup } from '@/components/app/brand';
import { RecoverySteps } from '@/components/backup/recovery-steps';
import { formatTimeSeconds } from '@/lib/format';
import { type PublicStatus, statusView } from '@/lib/recovery';
import { cn } from '@/lib/utils';
import { status as statusRoute } from '@/routes/recovery';

const POLL_MS = 2500;

/** Asks the server for the progress; null when it cannot be reached or does not answer as expected. */
async function fetchStatus(signal: AbortSignal): Promise<PublicStatus | null> {
    try {
        const res = await fetch(statusRoute.url(), {
            headers: { Accept: 'application/json' },
            cache: 'no-store',
            credentials: 'same-origin',
            signal,
        });
        if (!res.ok) return null;
        const body = (await res.json()) as { status?: PublicStatus };
        return body.status ?? null;
    } catch {
        return null;
    }
}

/**
 * SCR-MAINTENANCE: the public progress page of a recovery (docs/09 §9 step 6). It shows generic step labels
 * and a message, never business data, and asks `/pemulihan` for the state until the recovery ends; then it
 * sends the visitor back into the app. It needs no session and no database, which a recovery replaces.
 */
export default function RecoveryStatus({ status: initial }: { status: PublicStatus }) {
    const [status, setStatus] = useState(initial);
    const [lost, setLost] = useState(false);
    const view = statusView(status);
    const leaving = useRef(false);

    useEffect(() => {
        const controller = new AbortController();
        let inFlight = false;
        const timer = window.setInterval(async () => {
            if (inFlight || document.hidden) return;
            inFlight = true;
            const next = await fetchStatus(controller.signal);
            inFlight = false;
            if (controller.signal.aborted) return;
            setLost(next === null);
            if (next !== null) setStatus(next);
        }, POLL_MS);
        return () => {
            controller.abort();
            window.clearInterval(timer);
        };
    }, []);

    // When the recovery has ended the page returns to the app after a short read (longer for a warning).
    const leaveAfter = view.leaveAfter;
    useEffect(() => {
        if (leaveAfter === null || leaving.current) return;
        const timer = window.setTimeout(() => {
            leaving.current = true;
            window.location.assign('/');
        }, leaveAfter * 1000);
        return () => window.clearTimeout(timer);
    }, [leaveAfter]);

    const running = status.state === 'running';
    const problem = status.state === 'failed' || status.state === 'attention';

    return (
        <div className="flex min-h-dvh flex-col bg-background px-4 py-6 md:px-8">
            <Head title={view.title} />
            <header>
                <BrandLockup height={32} />
            </header>
            <main id="main" className="mx-auto flex w-full max-w-[480px] flex-1 flex-col justify-center py-8">
                <h1 className="text-title-page">{view.title}</h1>
                <p
                    role="status"
                    aria-live="polite"
                    className={cn('mt-2', problem ? 'font-medium text-destructive' : 'text-muted-foreground')}
                >
                    {view.message}
                </p>

                <RecoverySteps steps={status.steps} className="mt-6" />

                {status.started_at && (
                    <p className="text-caption tabular mt-4 text-muted-foreground">
                        Dimulai {formatTimeSeconds(status.started_at)} WIB
                    </p>
                )}
                {running && (
                    <p className="text-caption mt-1 text-muted-foreground">
                        Halaman ini diperbarui sendiri. Pemulihan bisa memakan waktu beberapa menit.
                    </p>
                )}
                {lost && (
                    <p role="status" className="text-caption mt-3 flex items-center gap-2 text-warning">
                        <CircleAlert aria-hidden className="size-4 shrink-0" />
                        Menyambungkan ulang ke server…
                    </p>
                )}
                {leaveAfter !== null && (
                    <p className="text-caption mt-3 text-muted-foreground">Membuka aplikasi sebentar lagi…</p>
                )}
            </main>
        </div>
    );
}
