import { CircleUserRound, type LucideIcon } from 'lucide-react';

import { edit as profileEdit } from '@/routes/profile';

import type { Role } from '@/types';

/**
 * Navigation of docs/04 §5.1. Each slice adds the entries whose routes it builds, so the shell
 * never links to a page that does not exist (no dead UI). Every entry is shown only when its
 * route permission holds; the server still enforces it.
 */
export type NavSub = {
    label: string;
    href: string;
    perm: string;
    /** Path prefix that marks the item active. */
    match: string;
};

export type NavEntry = {
    /** data-action ID from contracts/actions.json. */
    action: string;
    label: string;
    icon: LucideIcon;
    href: string;
    perm: string;
    match: string;
    section: NavSection;
    subs?: NavSub[];
};

export type NavSection = 'jual' | 'stok' | 'kelola';

export const SECTION_LABELS: Record<NavSection, string> = {
    jual: 'Penjualan',
    stok: 'Persediaan',
    kelola: 'Kelola',
};

/** Phone bottom navigation per role (docs/04 §5.1); Kasir has none. */
export const BOTTOM_NAV: Record<Role, string[]> = {
    cashier: [],
    admin: ['SHELL-NAV-HOME', 'SHELL-NAV-STOCK', 'SHELL-NAV-PRODUCTS', 'SHELL-NAV-SALES'],
    owner: ['SHELL-NAV-HOME', 'SHELL-NAV-SALES', 'SHELL-NAV-STOCK', 'SHELL-NAV-REPORTS'],
};

export function navigation(): NavEntry[] {
    return [];
}

/** Account pages for the account menu and Pencarian Cepat. */
export type AccountLink = { action: string; label: string; href: string; perm: string; icon: LucideIcon };

export function accountLinks(): AccountLink[] {
    return [
        { action: 'SHELL-PROFILE', label: 'Akun saya', href: profileEdit.url(), perm: 'auth', icon: CircleUserRound },
    ];
}

/** Tindakan of Pencarian Cepat (CMDK-ACTION): open pages and forms only, never commit. */
export type QuickAction = { label: string; href: string; perm: string; icon: LucideIcon };

export function quickActions(): QuickAction[] {
    return [];
}

export function isActive(currentPath: string, match: string): boolean {
    return currentPath === match || currentPath.startsWith(`${match}/`);
}
