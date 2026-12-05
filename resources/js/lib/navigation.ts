import {
    CircleUserRound,
    ClipboardCheck,
    KeyRound,
    type LucideIcon,
    Package,
    PackagePlus,
    ReceiptText,
    ScanBarcode,
    Settings,
    UserPlus,
    Warehouse,
} from 'lucide-react';

import { index as adminIndex } from '@/routes/admin';
import { create as usersCreate, index as usersIndex } from '@/routes/admin/users';
import { index as categoriesIndex } from '@/routes/categories';
import { edit as pinEdit } from '@/routes/pin';
import { index as posIndex } from '@/routes/pos';
import { create as productsCreate, index as productsIndex } from '@/routes/products';
import { edit as profileEdit } from '@/routes/profile';
import { index as salesIndex } from '@/routes/sales';
import { index as shiftsIndex } from '@/routes/shifts';
import { index as stockIndex } from '@/routes/stock';
import { index as countsIndex } from '@/routes/stock/counts';
import { index as documentsIndex } from '@/routes/stock/documents';
import { create as issueCreate } from '@/routes/stock/issue';
import { create as receiveCreate } from '@/routes/stock/receive';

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
    /** Path prefixes that belong to another sub-item, so this one is not marked active for them. */
    except?: string[];
};

export type NavEntry = {
    /** data-action ID from contracts/actions.json. */
    action: string;
    label: string;
    icon: LucideIcon;
    href: string;
    perm: string;
    match: string;
    /** Further path prefixes that mark the entry active (Transaksi also covers /shifts). */
    also?: string[];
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
    return [
        {
            action: 'SHELL-NAV-POS',
            label: 'Kasir',
            icon: ScanBarcode,
            href: posIndex.url(),
            perm: 'pos.sell',
            match: '/pos',
            section: 'jual',
        },
        {
            action: 'SHELL-NAV-SALES',
            label: 'Transaksi',
            icon: ReceiptText,
            href: salesIndex.url(),
            perm: 'pos.sell|sales.view_all',
            match: '/sales',
            also: ['/shifts'],
            section: 'jual',
            subs: [
                { label: 'Penjualan', href: salesIndex.url(), perm: 'pos.sell|sales.view_all', match: '/sales' },
                { label: 'Shift', href: shiftsIndex.url(), perm: 'shift.own|shift.manage', match: '/shifts' },
            ],
        },
        {
            action: 'SHELL-NAV-STOCK',
            label: 'Stok',
            icon: Warehouse,
            href: stockIndex.url(),
            perm: 'stock.view',
            match: '/stock',
            section: 'stok',
            subs: [
                {
                    label: 'Ringkasan stok',
                    href: stockIndex.url(),
                    perm: 'stock.view',
                    match: '/stock',
                    except: ['/stock/receive', '/stock/issue', '/stock/counts', '/stock/documents'],
                },
                { label: 'Terima barang', href: receiveCreate.url(), perm: 'stock.receive', match: '/stock/receive' },
                { label: 'Keluarkan barang', href: issueCreate.url(), perm: 'stock.issue', match: '/stock/issue' },
                { label: 'Hitung stok', href: countsIndex.url(), perm: 'stock.count', match: '/stock/counts' },
                { label: 'Riwayat dokumen', href: documentsIndex.url(), perm: 'stock.view', match: '/stock/documents' },
            ],
        },
        {
            action: 'SHELL-NAV-PRODUCTS',
            label: 'Produk',
            icon: Package,
            href: productsIndex.url(),
            perm: 'products.view',
            match: '/products',
            section: 'stok',
            subs: [
                { label: 'Produk', href: productsIndex.url(), perm: 'products.view', match: '/products' },
                { label: 'Kategori', href: categoriesIndex.url(), perm: 'categories.manage', match: '/categories' },
            ],
        },
        {
            action: 'SHELL-NAV-ADMIN',
            label: 'Pengaturan',
            icon: Settings,
            href: adminIndex.url(),
            perm: 'settings.manage|users.manage|audit.view',
            match: '/admin',
            section: 'kelola',
            subs: [{ label: 'Pengguna', href: usersIndex.url(), perm: 'users.manage', match: '/admin/users' }],
        },
    ];
}

/** Account pages for the account menu and Pencarian Cepat. */
export type AccountLink = { action: string; label: string; href: string; perm: string; icon: LucideIcon };

export function accountLinks(): AccountLink[] {
    return [
        { action: 'SHELL-PROFILE', label: 'Akun saya', href: profileEdit.url(), perm: 'auth', icon: CircleUserRound },
        { action: 'SHELL-PIN', label: 'PIN persetujuan', href: pinEdit.url(), perm: 'approvals.give', icon: KeyRound },
    ];
}

/** Tindakan of Pencarian Cepat (CMDK-ACTION): open pages and forms only, never commit. */
export type QuickAction = { label: string; href: string; perm: string; icon: LucideIcon };

export function quickActions(): QuickAction[] {
    return [
        { label: 'Tambah produk', href: productsCreate.url(), perm: 'products.manage', icon: PackagePlus },
        { label: 'Terima barang baru', href: receiveCreate.url(), perm: 'stock.receive', icon: Warehouse },
        { label: 'Mulai hitung stok', href: countsIndex.url(), perm: 'stock.count', icon: ClipboardCheck },
        { label: 'Tambah pengguna', href: usersCreate.url(), perm: 'users.manage', icon: UserPlus },
    ];
}

export function isActive(currentPath: string, match: string): boolean {
    return currentPath === match || currentPath.startsWith(`${match}/`);
}

/** An entry is active under its prefix or one of its further prefixes. */
export function isEntryActive(currentPath: string, entry: Pick<NavEntry, 'match' | 'also'>): boolean {
    return isActive(currentPath, entry.match) || (entry.also ?? []).some((p) => isActive(currentPath, p));
}

/** A sub-item is active under its prefix unless the path belongs to a sibling's prefix. */
export function isSubActive(currentPath: string, sub: NavSub): boolean {
    return isActive(currentPath, sub.match) && !(sub.except ?? []).some((e) => isActive(currentPath, e));
}
