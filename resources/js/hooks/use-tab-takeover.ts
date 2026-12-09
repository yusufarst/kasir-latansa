import { useEffect, useState, useSyncExternalStore } from 'react';

import { openChannel, TabCoordinator, tabKey, type TabStatus } from '@/lib/tab-takeover';
import { safeStorage } from '@/lib/device';
import { newUuid } from '@/lib/uuid';

/** RC-09: whether this Kasir tab may edit the cart, and POS-TAKEOVER to make it the active one. */
export function useTabTakeover(userId: number, outletId: number): { status: TabStatus; takeOver: () => void } {
    const [coordinator] = useState(
        () => new TabCoordinator(tabKey(userId, outletId), newUuid(), openChannel, safeStorage()),
    );
    const status = useSyncExternalStore(
        coordinator.subscribe,
        () => coordinator.status,
        () => 'active' as TabStatus,
    );

    useEffect(() => {
        coordinator.start();
        // A closed tab never unmounts React: release the hint on pagehide, rejoin when restored from the back/forward cache.
        const leave = () => coordinator.dispose();
        const back = (e: PageTransitionEvent) => e.persisted && coordinator.start();
        window.addEventListener('pagehide', leave);
        window.addEventListener('pageshow', back);
        return () => {
            window.removeEventListener('pagehide', leave);
            window.removeEventListener('pageshow', back);
            coordinator.dispose();
        };
    }, [coordinator]);

    return { status, takeOver: () => coordinator.takeOver() };
}
