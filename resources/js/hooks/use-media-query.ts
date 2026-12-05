import { useSyncExternalStore } from 'react';

/** Subscribes to a CSS media query; false during the first server-less render. */
export function useMediaQuery(query: string): boolean {
    return useSyncExternalStore(
        (notify) => {
            const mql = window.matchMedia(query);
            mql.addEventListener('change', notify);
            return () => mql.removeEventListener('change', notify);
        },
        () => window.matchMedia(query).matches,
        () => false,
    );
}

export const useIsPhone = () => !useMediaQuery('(min-width: 768px)');
export const useIsWide = () => useMediaQuery('(min-width: 1280px)');
