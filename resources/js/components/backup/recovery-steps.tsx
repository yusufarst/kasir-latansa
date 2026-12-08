import { CircleCheck, CircleDashed, CircleX, Loader, LoaderCircle } from 'lucide-react';

import type { StepView } from '@/lib/recovery';
import { cn } from '@/lib/utils';

function StepIcon({ status }: { status: StepView['status'] }) {
    switch (status) {
        case 'done':
            return <CircleCheck aria-hidden className="size-5 shrink-0 text-success" />;
        case 'running':
            // Spins only when motion is welcome; otherwise a still icon, and the text says it is running.
            return (
                <>
                    <LoaderCircle
                        aria-hidden
                        className="hidden size-5 shrink-0 text-primary motion-safe:block motion-safe:animate-spin"
                    />
                    <Loader aria-hidden className="size-5 shrink-0 text-primary motion-safe:hidden" />
                </>
            );
        case 'failed':
            return <CircleX aria-hidden className="size-5 shrink-0 text-destructive" />;
        default:
            return <CircleDashed aria-hidden className="size-5 shrink-0 text-muted-foreground" />;
    }
}

const STEP_WORD: Record<StepView['status'], string> = {
    done: 'selesai',
    running: 'sedang berjalan',
    failed: 'gagal',
    pending: 'menunggu',
};

/** The steps of a recovery and where it is: shared by the Owner's page and the public progress page. */
export function RecoverySteps({ steps, className }: { steps: StepView[]; className?: string }) {
    if (steps.length === 0) return null;
    return (
        <ol
            aria-label="Tahap pemulihan"
            className={cn('grid gap-1 rounded-[10px] border bg-background p-2', className)}
        >
            {steps.map((step) => (
                <li
                    key={step.key}
                    aria-current={step.status === 'running' ? 'step' : undefined}
                    className={cn(
                        'flex min-h-11 items-center gap-3 rounded-md px-2 text-sm',
                        step.status === 'running' && 'bg-accent font-medium',
                        step.status === 'pending' && 'text-muted-foreground',
                    )}
                >
                    <StepIcon status={step.status} />
                    <span className="flex-1">{step.label}</span>
                    <span className="text-caption text-muted-foreground">{STEP_WORD[step.status]}</span>
                </li>
            ))}
        </ol>
    );
}
