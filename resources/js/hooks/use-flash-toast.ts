import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';

import type { FlashToast } from '@/types/ui';

/** Server flash toasts (Inertia::flash('toast', …)); error toasts stay until dismissed (COMMON §5.4). */
export function useFlashToast(): void {
    useEffect(() => {
        return router.on('flash', (event) => {
            const data = (event as CustomEvent).detail?.flash?.toast as FlashToast | undefined;
            if (!data) return;
            toast[data.type](data.message, data.type === 'error' ? { duration: Infinity } : undefined);
        });
    }, []);
}
