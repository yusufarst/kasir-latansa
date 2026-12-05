import { Link } from '@inertiajs/react';

import { cn } from '@/lib/utils';
import { edit as profileEdit } from '@/routes/profile';
import { edit as passwordEdit } from '@/routes/user-password';

/**
 * SCR-ACCOUNT tabs. Keamanan (ACC-NAV-2FA) and PIN persetujuan (ACC-PIN) join in VS1 with their pages.
 */
export function AccountTabs({ current }: { current: 'profile' | 'password' }) {
    const tabs = [
        { key: 'profile', label: 'Profil', href: profileEdit.url(), action: 'SHELL-PROFILE' },
        { key: 'password', label: 'Kata sandi', href: passwordEdit.url(), action: 'ACC-NAV-PASSWORD' },
    ] as const;

    return (
        <nav aria-label="Bagian akun" className="-mx-4 mb-6 overflow-x-auto border-b px-4 md:mx-0 md:px-0">
            <ul className="flex gap-1">
                {tabs.map((t) => {
                    const active = t.key === current;
                    return (
                        <li key={t.key}>
                            <Link
                                href={t.href}
                                data-action={t.action}
                                aria-current={active ? 'page' : undefined}
                                preserveScroll
                                className={cn(
                                    'relative inline-flex h-11 items-center px-3 text-sm font-medium whitespace-nowrap transition-colors duration-[var(--dur-fast)]',
                                    active ? 'text-foreground' : 'text-muted-foreground hover:text-foreground',
                                    'after:absolute after:inset-x-3 after:bottom-[-1px] after:h-0.5 after:rounded-full after:transition-colors after:duration-[var(--dur-base)]',
                                    active ? 'after:bg-primary' : 'after:bg-transparent',
                                )}
                            >
                                {t.label}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
