import { router } from '@inertiajs/react';
import { useEffect } from 'react';
import { toast } from 'sonner';

import type { FlashToast } from '@/types/ui';

/**
 * Server flash toasts (Inertia::flash('toast', …)); error toasts stay until dismissed (COMMON §5.4).
 * A toast with `undo` carries an Urungkan action that posts the server's undo URL for 6 s (docs/04 §9.3).
 */
export function useFlashToast(): void {
    useEffect(() => {
        return router.on('flash', (event) => {
            const data = (event as CustomEvent).detail?.flash?.toast as FlashToast | undefined;
            if (!data) return;
            const undo = data.undo;
            toast[data.type](data.message, {
                ...(data.type === 'error' ? { duration: Infinity } : undo ? { duration: 6000 } : {}),
                ...(undo
                    ? {
                          action: {
                              label: 'Urungkan',
                              onClick: () => router.post(undo.url, {}, { preserveScroll: true }),
                          },
                      }
                    : {}),
            });
        });
    }, []);
}
