import { Link } from '@inertiajs/react';

import { useCan } from '@/lib/permissions';
import { index as salesIndex } from '@/routes/sales';
import { index as shiftsIndex } from '@/routes/shifts';

/**
 * The tabs of Transaksi (W-15): Penjualan (SHIFTS-TAB-SALES) and Shift (SALES-TAB-SHIFTS). A tab shows only for
 * a user who holds its route permission, and a single tab is not a choice, so nothing shows then.
 */
export function SalesTabs({ current }: { current: 'sales' | 'shifts' }) {
    const can = useCan();
    const tabs = [
        {
            key: 'sales',
            label: 'Penjualan',
            href: salesIndex.url(),
            action: 'SHIFTS-TAB-SALES',
            show: can('pos.sell|sales.view_all'),
        },
        {
            key: 'shifts',
            label: 'Shift',
            href: shiftsIndex.url(),
            action: 'SALES-TAB-SHIFTS',
            show: can('shift.own|shift.manage'),
        },
    ] as const;
    const visible = tabs.filter((t) => t.show);
    if (visible.length < 2) return null;

    return (
        <nav aria-label="Bagian Transaksi" className="-mx-4 mb-4 overflow-x-auto border-b px-4 md:mx-0 md:px-0">
            <ul className="flex gap-1">
                {visible.map((t) => {
                    const active = t.key === current;
                    return (
                        <li key={t.key}>
                            {active ? (
                                <span
                                    aria-current="page"
                                    className="relative inline-flex h-11 items-center px-3 text-sm font-medium whitespace-nowrap text-foreground after:absolute after:inset-x-3 after:bottom-[-1px] after:h-0.5 after:rounded-full after:bg-primary"
                                >
                                    {t.label}
                                </span>
                            ) : (
                                <Link
                                    href={t.href}
                                    data-action={t.action}
                                    className="relative inline-flex h-11 items-center px-3 text-sm font-medium whitespace-nowrap text-muted-foreground transition-colors duration-[var(--dur-fast)] hover:text-foreground"
                                >
                                    {t.label}
                                </Link>
                            )}
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
