import { Link, usePage } from '@inertiajs/react';

import { useCan } from '@/lib/permissions';
import { isLockedForTwoFactor } from '@/lib/shell';
import { cn } from '@/lib/utils';
import { edit as pinEdit } from '@/routes/pin';
import { edit as profileEdit } from '@/routes/profile';
import { show as twoFactorShow } from '@/routes/two-factor';
import { edit as passwordEdit } from '@/routes/user-password';

const TWO_FACTOR_LOCK_REASON = 'Aktifkan verifikasi dua langkah di halaman Keamanan dulu.';

/**
 * SCR-ACCOUNT tabs. Keamanan (ACC-NAV-2FA) is for Owner and Admin Operasional only (D-10); PIN persetujuan
 * (SHELL-PIN) needs the approvals.give permission. The server enforces both.
 */
export function AccountTabs({ current }: { current: 'profile' | 'password' | 'security' | 'pin' }) {
    const can = useCan();
    const { auth, twoFactorRequired } = usePage().props;
    const role = auth.user?.role;
    const tabs = [
        { key: 'profile', label: 'Profil', href: profileEdit.url(), action: 'SHELL-PROFILE', show: true },
        { key: 'password', label: 'Kata sandi', href: passwordEdit.url(), action: 'ACC-NAV-PASSWORD', show: true },
        {
            key: 'security',
            label: 'Keamanan',
            href: twoFactorShow.url(),
            action: 'ACC-NAV-2FA',
            show: role === 'owner' || role === 'admin',
        },
        { key: 'pin', label: 'PIN persetujuan', href: pinEdit.url(), action: 'SHELL-PIN', show: can('approvals.give') },
    ] as const;

    return (
        <nav aria-label="Bagian akun" className="-mx-4 mb-6 overflow-x-auto border-b px-4 md:mx-0 md:px-0">
            <ul className="flex gap-1">
                {tabs
                    .filter((t) => t.show)
                    .map((t) => {
                        const active = t.key === current;
                        const locked = isLockedForTwoFactor(twoFactorRequired, t.action);
                        return (
                            <li key={t.key}>
                                {locked ? (
                                    <button
                                        type="button"
                                        disabled
                                        data-action={t.action}
                                        title={TWO_FACTOR_LOCK_REASON}
                                        className="relative inline-flex h-11 cursor-not-allowed items-center px-3 text-sm font-medium whitespace-nowrap text-muted-foreground opacity-50"
                                    >
                                        {t.label}
                                    </button>
                                ) : (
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
                                )}
                            </li>
                        );
                    })}
            </ul>
        </nav>
    );
}
