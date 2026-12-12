// Wayfinder URLs of the Beranda and Laporan drill-downs (kept apart from lib/reports.ts so the pure helpers
// stay testable without generated routes).
import { index as backupIndex } from '@/routes/admin/backup';
import { index as usersIndex } from '@/routes/admin/users';
import { index as productsIndex } from '@/routes/products';
import { index as reportsIndex } from '@/routes/reports';
import { index as salesIndex } from '@/routes/sales';
import { index as shiftsIndex, show as shiftShow } from '@/routes/shifts';
import { index as stockIndex } from '@/routes/stock';
import { index as countsIndex, show as countShow } from '@/routes/stock/counts';

/** Wayfinder URL of a server-composed target (route name + params), or null for a route this app does not know. */
export function queueHref(route: string, params: Record<string, string | number>): string | null {
    switch (route) {
        case 'shifts.show':
            return shiftShow.url({ shift: Number(params.shift) });
        case 'shifts.index':
            return shiftsIndex.url({ query: params });
        case 'reports.index':
            return reportsIndex.url({ query: params });
        case 'stock.index':
            return stockIndex.url({ query: params });
        case 'products.index':
            return productsIndex.url({ query: params });
        case 'admin.users.index':
            return usersIndex.url({ query: params });
        case 'admin.backup.index':
            return backupIndex.url();
        case 'stock.counts.show':
            return countShow.url({ count: params.count });
        case 'stock.counts.index':
            return countsIndex.url({ query: params });
        default:
            return null;
    }
}

export function reportHref(tab: string, from: string, to: string): string {
    return reportsIndex.url({ query: { tab, from, to } });
}

export function salesHref(from: string, to: string): string {
    return salesIndex.url({ query: { from, to, status: 'COMPLETED' } });
}
