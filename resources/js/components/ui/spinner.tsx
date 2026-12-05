import { LoaderCircle } from 'lucide-react';

import { cn } from '@/lib/utils';

// Decorative: busy buttons swap their label (e.g. "Menyimpan…"), which is what assistive tech reads.
function Spinner({ className, ...props }: React.ComponentProps<'svg'>) {
    return <LoaderCircle aria-hidden className={cn('size-4 animate-spin', className)} {...props} />;
}

export { Spinner };
