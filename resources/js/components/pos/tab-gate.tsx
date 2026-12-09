import { MonitorSmartphone } from 'lucide-react';
import type { ReactNode } from 'react';

import { PageBody } from '@/components/app/page-header';
import { Button } from '@/components/ui/button';
import { useTabTakeover } from '@/hooks/use-tab-takeover';

/**
 * RC-09: one Kasir tab per user and outlet edits the cart. Another tab shows this notice instead of the register, so
 * nothing in it can be scanned, edited or paid; "Pakai tab ini" (POS-TAKEOVER) hands the cart over to this tab.
 */
export function TabGate({ userId, outletId, children }: { userId: number; outletId: number; children: ReactNode }) {
    const { status, takeOver } = useTabTakeover(userId, outletId);

    // 'checking' lasts at most a moment and only when a stale hint is found; nothing is shown meanwhile.
    if (status === 'checking') return null;
    if (status === 'active') return <>{children}</>;

    return (
        <PageBody width="task">
            <div
                role="alert"
                data-testid="tab-blocked"
                className="flex flex-col items-start gap-4 rounded-lg border border-warning/40 bg-warning-tint p-4 text-warning"
            >
                <div className="flex items-start gap-3">
                    <MonitorSmartphone className="mt-0.5 size-5 shrink-0" aria-hidden />
                    <div className="grid gap-1">
                        <p className="font-medium">Kasir sudah terbuka di tab lain.</p>
                        <p className="text-sm">Tab ini hanya bisa dilihat. Keranjang ada di tab yang sedang aktif.</p>
                    </div>
                </div>
                <Button type="button" data-action="POS-TAKEOVER" onClick={takeOver}>
                    Pakai tab ini
                </Button>
            </div>
        </PageBody>
    );
}
