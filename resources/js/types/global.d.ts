import type { Auth } from '@/types/auth';

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            auth: Auth;
            flags: { discount: boolean; costing: boolean };
            sidebarOpen: boolean;
            [key: string]: unknown;
        };
        flashDataType: {
            toast?: { type: 'success' | 'error' | 'info'; message: string };
        };
    }
}
