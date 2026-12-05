import { createInertiaApp } from '@inertiajs/react';

import { AppShell } from '@/components/app/app-shell';
import { TooltipProvider } from '@/components/ui/tooltip';
import AuthLayout from '@/layouts/auth-layout';

void createInertiaApp({
    // COMMON-STANDARD §6.2: the tab reads "{Halaman} · Kasir Latansa".
    title: (title) => (title ? `${title} · Kasir Latansa` : 'Kasir Latansa'),
    layout: (name) => {
        switch (true) {
            case name.startsWith('errors/'):
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            default:
                return AppShell;
        }
    },
    strictMode: true,
    withApp(app) {
        return <TooltipProvider delayDuration={300}>{app}</TooltipProvider>;
    },
    progress: {
        delay: 300,
        color: 'var(--primary)',
        showSpinner: false,
    },
});
