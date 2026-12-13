import type { Auth } from '@/types/auth';

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            auth: Auth;
            flags: { discount: boolean; costing: boolean };
            sidebarOpen: boolean;
            /** The user's own OPEN or COUNTED shift at the active outlet (SHELL-SHIFT-MENU). */
            ownShift: { id: number; status: 'OPEN' | 'COUNTED'; openedAt: string } | null;
            outlet: { id: number; code: string; name: string } | null;
            [key: string]: unknown;
        };
        flashDataType: {
            toast?: { type: 'success' | 'error' | 'info' | 'warning'; message: string };
            /** Shown once after creating a user or resetting a password (USR-SAVE, USR-RESET). */
            temporaryPassword?: { username: string; password: string };
            /** The category just created, selected by PF-CATEGORY-NEW in the product form (KASIR-GAP-011). */
            createdCategory?: { id: number; name: string };
        };
    }
}
