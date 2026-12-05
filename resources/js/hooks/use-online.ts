import { useSyncExternalStore } from 'react';

/** Browser connectivity (navigator.onLine); commits wait with "Menunggu koneksi" while false (docs/04 §9.4). */
export function useOnline(): boolean {
    return useSyncExternalStore(
        (notify) => {
            window.addEventListener('online', notify);
            window.addEventListener('offline', notify);
            return () => {
                window.removeEventListener('online', notify);
                window.removeEventListener('offline', notify);
            };
        },
        () => navigator.onLine,
        () => true,
    );
}
