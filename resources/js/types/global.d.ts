import type { Auth } from '@/types/auth';

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            auth: Auth;
            flags: { discount: boolean; costing: boolean };
            sidebarOpen: boolean;
            outlet: { id: number; code: string; name: string } | null;
            [key: string]: unknown;
        };
        flashDataType: {
            toast?: { type: 'success' | 'error' | 'info' | 'warning'; message: string };
            /** Shown once after creating a user or resetting a password (USR-SAVE, USR-RESET). */
            temporaryPassword?: { username: string; password: string };
        };
    }
}
