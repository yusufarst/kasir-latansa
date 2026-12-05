import { cn } from '@/lib/utils';

// COMMON-STANDARD §7: gentle opacity pulse (1.6 s), no shimmer; static under reduced motion.
function Skeleton({ className, ...props }: React.ComponentProps<'div'>) {
    return <div data-slot="skeleton" className={cn('animate-pulse-soft rounded-md bg-muted', className)} {...props} />;
}

export { Skeleton };
