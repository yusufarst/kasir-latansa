import { Link, router, usePage } from '@inertiajs/react';
import {
    ChevronDown,
    ChevronsUpDown,
    LogOut,
    Menu,
    PanelLeftClose,
    PanelLeftOpen,
    Search,
    ShieldCheck,
    WifiOff,
} from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';

import { BrandLockup, BrandMark } from '@/components/app/brand';
import { CommandPalette } from '@/components/app/command-palette';
import { CashMovementHost } from '@/components/shifts/cash-movement-dialog';
import { ShiftChip } from '@/components/shifts/shift-chip';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Sheet, SheetContent, SheetDescription, SheetTitle } from '@/components/ui/sheet';
import { Toaster } from '@/components/ui/sonner';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useFlashToast } from '@/hooks/use-flash-toast';
import { useIsPhone, useIsWide } from '@/hooks/use-media-query';
import {
    accountLinks,
    BOTTOM_NAV,
    isEntryActive,
    isSubActive,
    navigation,
    type NavEntry,
    SECTION_LABELS,
    type NavSection,
} from '@/lib/navigation';
import { useCan } from '@/lib/permissions';
import { isCommitInFlight, isLockedForTwoFactor, openPalette } from '@/lib/shell';
import { cn } from '@/lib/utils';
import { logout } from '@/routes';
import { show as twoFactorShow } from '@/routes/two-factor';

const TWO_FACTOR_LOCK_REASON = 'Aktifkan verifikasi dua langkah di halaman Keamanan dulu.';

export type AppShellProps = {
    children: ReactNode;
    /** Page title for the phone top app bar. */
    title?: string;
    /** Task screens own a sticky action bar: no bottom navigation (COMMON-STANDARD §5.3). */
    task?: boolean;
    /** Dense task screens such as the POS open with the rail. */
    rail?: boolean;
    /** Context chip for the phone top bar and the page header (shift chip, outlet). */
    chip?: ReactNode;
};

const SIDEBAR_COOKIE = 'sidebar_state';

function currentPath(url: string): string {
    return url.split('?')[0].replace(/\/$/, '') || '/';
}

/**
 * SCR-SHELL (COMMON-STANDARD §5.3, docs/04 §5.2): from 768 px the canvas frame with the page in a white
 * inset panel, the 64 px icon rail to 1279 px and the 240 px sidebar from 1280 px; below 768 px the top
 * app bar, the navigation drawer and the role's bottom navigation.
 */
export function AppShell({ children, title, task = false, rail = false, chip }: AppShellProps) {
    const page = usePage();
    const { auth, sidebarOpen, ownShift, twoFactorRequired } = page.props;
    const can = useCan();
    const isPhone = useIsPhone();
    const isWide = useIsWide();
    const [expandedPref, setExpandedPref] = useState<boolean>(sidebarOpen);
    const [drawerOpen, setDrawerOpen] = useState(false);
    const keyboardOpen = useKeyboardOpen();
    const online = useOnline();
    useFlashToast();

    const path = currentPath(page.url);
    const search = page.url.includes('?') ? page.url.slice(page.url.indexOf('?')) : '';
    const entries = navigation().filter((e) => can(e.perm));
    const role = auth.user?.role ?? 'cashier';
    const bottom = BOTTOM_NAV[role]
        .map((id) => entries.find((e) => e.action === id))
        .filter((e): e is NavEntry => e !== undefined);
    // Task screens show their sticky action bar instead of the bottom navigation, so for them the menu button
    // returns to the top bar and the title replaces the logo (docs/04 §5.2); the keyboard only hides the bar.
    const hasBottomNav = bottom.length >= 3 && !task;
    const showBottomNav = isPhone && hasBottomNav && !keyboardOpen;
    const onBottomDestination = hasBottomNav && bottom.some((e) => isEntryActive(path, e));

    const expanded = isWide && expandedPref && !rail;

    const toggleSidebar = () => {
        const next = !expandedPref;
        setExpandedPref(next);
        document.cookie = `${SIDEBAR_COOKIE}=${next}; path=/; max-age=${60 * 60 * 24 * 365}; SameSite=Lax`;
    };

    useEffect(() => router.on('navigate', () => setDrawerOpen(false)), []);

    return (
        <div className="min-h-dvh bg-background text-foreground md:flex md:h-dvh md:overflow-hidden md:bg-canvas">
            <a
                href="#main"
                data-action="SHELL-SKIP"
                className="sr-only z-[60] rounded-md bg-primary px-4 py-2 text-primary-foreground focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
                onClick={(e) => {
                    e.preventDefault();
                    document.getElementById('main')?.focus();
                }}
            >
                Lewati ke konten
            </a>

            {/* Sidebar / rail from 768 px */}
            <aside
                aria-label="Navigasi utama"
                className={cn(
                    'hidden shrink-0 flex-col bg-sidebar transition-[width] duration-[var(--dur-slow)] ease-[var(--ease-standard)] md:flex',
                    expanded ? 'w-60' : 'w-16',
                )}
            >
                <div
                    className={cn('flex h-14 items-center', expanded ? 'justify-between pr-2 pl-4' : 'justify-center')}
                >
                    {/* Identity only: the contract has no logo action, so the logo is not a control (no dead UI). */}
                    {expanded ? <BrandLockup /> : <BrandMark />}
                    {isWide && !rail && expanded && <SidebarToggle expanded onClick={toggleSidebar} />}
                </div>

                <div className={cn('px-3 pb-2', !expanded && 'flex justify-center px-0')}>
                    <SearchTrigger compact={!expanded} disabled={twoFactorRequired} />
                </div>

                <nav className="flex-1 overflow-y-auto px-3 pb-3" aria-label="Menu">
                    <NavGroups
                        entries={entries}
                        path={path}
                        search={search}
                        compact={!expanded}
                        locked={twoFactorRequired}
                    />
                </nav>

                {isWide && !rail && !expanded && (
                    <div className="flex justify-center pb-1">
                        <SidebarToggle expanded={false} onClick={toggleSidebar} />
                    </div>
                )}
                {!twoFactorRequired && path !== '/pos' && (
                    <div className={cn('px-3 pb-2', !expanded && 'flex justify-center px-0')}>
                        <ShiftChip rail={!expanded} />
                    </div>
                )}
                <div className={cn('border-t border-sidebar-border p-2', !expanded && 'flex justify-center')}>
                    <AccountMenu compact={!expanded} />
                </div>
            </aside>

            <div className="flex min-w-0 flex-1 flex-col md:p-2 md:pl-0">
                {/* Phone top app bar */}
                <header className="sticky top-0 z-30 flex h-14 items-center gap-1 border-b bg-background px-2 md:hidden">
                    {!hasBottomNav && (
                        <button
                            type="button"
                            data-action="SHELL-MENU-SHEET"
                            aria-label="Menu"
                            onClick={() => setDrawerOpen(true)}
                            className="inline-flex size-11 items-center justify-center rounded-md [@media(hover:hover)]:hover:bg-accent"
                        >
                            <Menu className="size-5" />
                        </button>
                    )}
                    <div className={cn('min-w-0 flex-1', hasBottomNav && 'pl-2')}>
                        {onBottomDestination || !title ? (
                            <BrandLockup height={24} />
                        ) : (
                            <span className="block truncate text-base font-semibold">{title}</span>
                        )}
                    </div>
                    {!twoFactorRequired && <ShiftChip className="mr-1" />}
                    {chip}
                    <button
                        type="button"
                        data-action="CMDK-OPEN"
                        aria-label="Cari"
                        disabled={isLockedForTwoFactor(twoFactorRequired, 'CMDK-OPEN')}
                        title={
                            isLockedForTwoFactor(twoFactorRequired, 'CMDK-OPEN') ? TWO_FACTOR_LOCK_REASON : undefined
                        }
                        onClick={openPalette}
                        className={cn(
                            'inline-flex size-11 items-center justify-center rounded-md',
                            twoFactorRequired
                                ? 'cursor-not-allowed text-muted-foreground opacity-50'
                                : '[@media(hover:hover)]:hover:bg-accent',
                        )}
                    >
                        <Search className="size-5" />
                    </button>
                </header>

                {!online && (
                    <div
                        role="status"
                        className="flex items-start gap-2 border-b border-warning/30 bg-warning-tint px-4 py-2 text-sm text-warning md:mb-2 md:rounded-lg md:border"
                    >
                        <WifiOff className="mt-0.5 size-4 shrink-0" aria-hidden />
                        <span>
                            Tidak ada koneksi. Anda tetap bisa scan; pembayaran dan penyimpanan menunggu koneksi.
                        </span>
                    </div>
                )}

                <main
                    id="main"
                    tabIndex={-1}
                    className={cn(
                        'flex-1 bg-background outline-none md:overflow-y-auto md:rounded-xl md:border',
                        showBottomNav && 'pb-[calc(56px+env(safe-area-inset-bottom))]',
                    )}
                >
                    <div key={path} className="animate-page-in">
                        {children}
                    </div>
                </main>

                {showBottomNav && (
                    <nav
                        data-bottom-nav
                        aria-label="Navigasi bawah"
                        className="pb-safe fixed inset-x-0 bottom-0 z-30 border-t bg-background md:hidden"
                    >
                        <ul className="grid h-14 grid-cols-5">
                            {bottom.map((e) => {
                                const active = isEntryActive(path, e);
                                return (
                                    <li key={e.action}>
                                        {isLockedForTwoFactor(twoFactorRequired, e.action) ? (
                                            <button
                                                type="button"
                                                disabled
                                                data-action="SHELL-BOTTOM-NAV"
                                                title={TWO_FACTOR_LOCK_REASON}
                                                className="flex h-14 w-full cursor-not-allowed flex-col items-center justify-center gap-0.5 text-[11px] leading-4 font-medium text-muted-foreground opacity-50"
                                            >
                                                <e.icon className="size-5" aria-hidden />
                                                {e.label}
                                            </button>
                                        ) : (
                                            <Link
                                                href={e.href}
                                                data-action="SHELL-BOTTOM-NAV"
                                                aria-current={active ? 'page' : undefined}
                                                className={cn(
                                                    'flex h-14 flex-col items-center justify-center gap-0.5 text-[11px] leading-4 font-medium',
                                                    active ? 'text-primary' : 'text-muted-foreground',
                                                )}
                                            >
                                                <e.icon className="size-5" aria-hidden />
                                                {e.label}
                                            </Link>
                                        )}
                                    </li>
                                );
                            })}
                            <li>
                                <button
                                    type="button"
                                    data-action="SHELL-BOTTOM-NAV"
                                    onClick={() => setDrawerOpen(true)}
                                    className="flex h-14 w-full flex-col items-center justify-center gap-0.5 text-[11px] leading-4 font-medium text-muted-foreground"
                                >
                                    <Menu className="size-5" aria-hidden />
                                    Menu
                                </button>
                            </li>
                        </ul>
                    </nav>
                )}
            </div>

            {/* Phone navigation drawer */}
            <Sheet open={drawerOpen} onOpenChange={setDrawerOpen}>
                <SheetContent side="left" className="w-[85%] max-w-[300px] gap-0 bg-sidebar p-0">
                    <SheetTitle className="sr-only">Menu</SheetTitle>
                    <SheetDescription className="sr-only">Navigasi aplikasi dan akun</SheetDescription>
                    <div className="flex h-14 items-center px-4">
                        <BrandLockup />
                    </div>
                    <nav className="flex-1 overflow-y-auto px-3 pb-3" aria-label="Menu">
                        <NavGroups
                            entries={entries}
                            path={path}
                            search={search}
                            compact={false}
                            locked={twoFactorRequired}
                        />
                    </nav>
                    <div className="pb-safe border-t border-sidebar-border p-2">
                        <AccountMenu compact={false} />
                    </div>
                </SheetContent>
            </Sheet>

            {!twoFactorRequired && <CashMovementHost shiftId={ownShift?.status === 'OPEN' ? ownShift.id : null} />}
            <CommandPalette />
            <Toaster />
        </div>
    );
}

function SidebarToggle({ expanded, onClick }: { expanded: boolean; onClick: () => void }) {
    const label = expanded ? 'Ciutkan menu' : 'Lebarkan menu';
    const Icon = expanded ? PanelLeftClose : PanelLeftOpen;
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <button
                    type="button"
                    data-action="SHELL-SIDEBAR"
                    aria-label={label}
                    onClick={onClick}
                    className="inline-flex size-8 items-center justify-center rounded-md text-muted-foreground [@media(hover:hover)]:hover:bg-sidebar-accent"
                >
                    <Icon className="size-4" />
                </button>
            </TooltipTrigger>
            <TooltipContent side="right">{label}</TooltipContent>
        </Tooltip>
    );
}

function SearchTrigger({ compact, disabled }: { compact: boolean; disabled: boolean }) {
    const isMac = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/.test(navigator.platform);
    const tip = disabled ? TWO_FACTOR_LOCK_REASON : `Cari… (${isMac ? '⌘K' : 'Ctrl K'})`;
    if (compact) {
        return (
            <Tooltip>
                <TooltipTrigger asChild>
                    <span className="inline-flex">
                        <button
                            type="button"
                            data-action="CMDK-OPEN"
                            aria-label="Cari…"
                            disabled={disabled}
                            title={disabled ? TWO_FACTOR_LOCK_REASON : undefined}
                            onClick={openPalette}
                            className={cn(
                                'inline-flex size-10 items-center justify-center rounded-md text-muted-foreground',
                                disabled
                                    ? 'cursor-not-allowed opacity-50'
                                    : '[@media(hover:hover)]:hover:bg-sidebar-accent',
                            )}
                        >
                            <Search className="size-4" />
                        </button>
                    </span>
                </TooltipTrigger>
                <TooltipContent side="right">{tip}</TooltipContent>
            </Tooltip>
        );
    }
    const trigger = (
        <button
            type="button"
            data-action="CMDK-OPEN"
            disabled={disabled}
            title={disabled ? TWO_FACTOR_LOCK_REASON : undefined}
            onClick={openPalette}
            className={cn(
                'flex h-9 w-full items-center gap-2 rounded-md border border-sidebar-border bg-background px-3 text-sm text-muted-foreground transition-[border-color] duration-[var(--dur-fast)]',
                disabled ? 'cursor-not-allowed opacity-50' : '[@media(hover:hover)]:hover:border-input',
            )}
        >
            <Search className="size-4" aria-hidden />
            <span className="flex-1 text-left">Cari…</span>
            <kbd className="rounded-sm border px-1.5 text-[11px] leading-4 font-medium">{isMac ? '⌘K' : 'Ctrl K'}</kbd>
        </button>
    );
    if (!disabled) return trigger;
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <span className="block w-full">{trigger}</span>
            </TooltipTrigger>
            <TooltipContent side="right">{TWO_FACTOR_LOCK_REASON}</TooltipContent>
        </Tooltip>
    );
}

function NavGroups({
    entries,
    path,
    search,
    compact,
    locked,
}: {
    entries: NavEntry[];
    path: string;
    search: string;
    compact: boolean;
    locked: boolean;
}) {
    const sections = (['utama', 'jual', 'stok', 'kelola'] as NavSection[])
        .map((s) => ({ key: s, items: entries.filter((e) => e.section === s) }))
        .filter((s) => s.items.length > 0);

    return (
        <div className="flex flex-col gap-4">
            {sections.map((section) => (
                <div key={section.key}>
                    {!compact && SECTION_LABELS[section.key] && (
                        <div className="text-caption px-2 pb-1 tracking-[0.04em] text-muted-foreground uppercase">
                            {SECTION_LABELS[section.key]}
                        </div>
                    )}
                    <ul className={cn('flex flex-col gap-0.5', compact && 'items-center')}>
                        {section.items.map((entry) => (
                            <li key={entry.action} className={cn(compact && 'w-10')}>
                                {compact ? (
                                    <RailItem entry={entry} path={path} search={search} locked={locked} />
                                ) : (
                                    <SidebarItem entry={entry} path={path} search={search} locked={locked} />
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            ))}
        </div>
    );
}

function useVisibleSubs(entry: NavEntry) {
    const can = useCan();
    return (entry.subs ?? []).filter((s) => can(s.perm));
}

function SidebarItem({
    entry,
    path,
    search,
    locked,
}: {
    entry: NavEntry;
    path: string;
    search: string;
    locked: boolean;
}) {
    const subs = useVisibleSubs(entry);
    const active = isEntryActive(path, entry) || subs.some((s) => isSubActive(path, s, search));
    const [open, setOpen] = useState(active);
    const rowBase =
        'flex h-11 w-full items-center gap-2 rounded-md px-2 text-sm md:h-[34px] transition-[background-color,color] duration-[var(--dur-fast)]';

    if (locked) {
        return (
            <Tooltip>
                <TooltipTrigger asChild>
                    <span className="block w-full">
                        <button
                            type="button"
                            disabled
                            data-action={entry.action}
                            title={TWO_FACTOR_LOCK_REASON}
                            className={cn(rowBase, 'cursor-not-allowed text-muted-foreground opacity-50')}
                        >
                            <entry.icon className="size-4 shrink-0" aria-hidden />
                            <span className="truncate">{entry.label}</span>
                        </button>
                    </span>
                </TooltipTrigger>
                <TooltipContent side="right">{`${entry.label} — ${TWO_FACTOR_LOCK_REASON}`}</TooltipContent>
            </Tooltip>
        );
    }

    if (subs.length === 0) {
        return (
            <Link
                href={entry.href}
                data-action={entry.action}
                aria-current={active ? 'page' : undefined}
                className={cn(
                    rowBase,
                    active
                        ? 'bg-sidebar-primary font-medium text-sidebar-primary-foreground'
                        : '[@media(hover:hover)]:hover:bg-sidebar-accent',
                )}
            >
                <entry.icon className="size-4 shrink-0" aria-hidden />
                <span className="truncate">{entry.label}</span>
            </Link>
        );
    }

    return (
        <div>
            <button
                type="button"
                data-action={entry.action}
                aria-expanded={open}
                onClick={() => setOpen((v) => !v)}
                className={cn(
                    rowBase,
                    active && !open
                        ? 'bg-sidebar-primary text-sidebar-primary-foreground'
                        : '[@media(hover:hover)]:hover:bg-sidebar-accent',
                    active && 'font-medium',
                )}
            >
                <entry.icon className="size-4 shrink-0" aria-hidden />
                <span className="flex-1 truncate text-left">{entry.label}</span>
                <ChevronDown
                    className={cn(
                        'size-4 shrink-0 transition-transform duration-[var(--dur-base)] ease-[var(--ease-standard)]',
                        open && 'rotate-180',
                    )}
                    aria-hidden
                />
            </button>
            <div
                className={cn(
                    'grid transition-[grid-template-rows] duration-[var(--dur-base)] ease-[var(--ease-standard)]',
                    open ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]',
                )}
            >
                <ul className="overflow-hidden" inert={!open}>
                    {subs.map((sub) => {
                        const subActive = isSubActive(path, sub, search);
                        return (
                            <li key={sub.href}>
                                <Link
                                    href={sub.href}
                                    data-action="SHELL-NAV-SUB"
                                    aria-current={subActive ? 'page' : undefined}
                                    className={cn(
                                        'mt-0.5 flex h-11 items-center rounded-md pr-2 pl-8 text-sm transition-[background-color,color] duration-[var(--dur-fast)] md:h-8',
                                        subActive
                                            ? 'bg-sidebar-primary font-medium text-sidebar-primary-foreground'
                                            : 'text-foreground [@media(hover:hover)]:hover:bg-sidebar-accent',
                                    )}
                                >
                                    <span className="truncate">{sub.label}</span>
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            </div>
        </div>
    );
}

function RailItem({ entry, path, search, locked }: { entry: NavEntry; path: string; search: string; locked: boolean }) {
    const subs = useVisibleSubs(entry);
    const active = isEntryActive(path, entry) || subs.some((s) => isSubActive(path, s, search));
    const cls = cn(
        'inline-flex size-10 items-center justify-center rounded-md transition-[background-color,color] duration-[var(--dur-fast)]',
        active ? 'bg-sidebar-primary text-sidebar-primary-foreground' : '[@media(hover:hover)]:hover:bg-sidebar-accent',
    );

    if (locked) {
        return (
            <Tooltip>
                <TooltipTrigger asChild>
                    <span className="inline-flex">
                        <button
                            type="button"
                            disabled
                            data-action={entry.action}
                            aria-label={entry.label}
                            title={TWO_FACTOR_LOCK_REASON}
                            className="inline-flex size-10 cursor-not-allowed items-center justify-center rounded-md text-muted-foreground opacity-50"
                        >
                            <entry.icon className="size-4" aria-hidden />
                        </button>
                    </span>
                </TooltipTrigger>
                <TooltipContent side="right">{`${entry.label} — ${TWO_FACTOR_LOCK_REASON}`}</TooltipContent>
            </Tooltip>
        );
    }

    if (subs.length === 0) {
        return (
            <Tooltip>
                <TooltipTrigger asChild>
                    <Link
                        href={entry.href}
                        data-action={entry.action}
                        aria-label={entry.label}
                        aria-current={active ? 'page' : undefined}
                        className={cls}
                    >
                        <entry.icon className="size-4" aria-hidden />
                    </Link>
                </TooltipTrigger>
                <TooltipContent side="right">{entry.label}</TooltipContent>
            </Tooltip>
        );
    }

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button type="button" data-action={entry.action} aria-label={entry.label} className={cls}>
                    <entry.icon className="size-4" aria-hidden />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent side="right" align="start" className="min-w-48">
                <DropdownMenuLabel>{entry.label}</DropdownMenuLabel>
                {subs.map((sub) => (
                    <DropdownMenuItem key={sub.href} asChild>
                        <Link
                            href={sub.href}
                            data-action="SHELL-NAV-SUB"
                            aria-current={isSubActive(path, sub, search) ? 'page' : undefined}
                        >
                            {sub.label}
                        </Link>
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

function AccountMenu({ compact }: { compact: boolean }) {
    const { auth, twoFactorRequired } = usePage().props;
    const can = useCan();
    const user = auth.user;
    if (!user) return null;
    const initial = user.name.trim().charAt(0).toUpperCase() || '?';

    return (
        <DropdownMenu>
            <DropdownMenuTrigger asChild>
                <button
                    type="button"
                    data-action="SHELL-ACCOUNT-MENU"
                    aria-label={compact ? `Akun: ${user.name}, ${user.roleLabel}` : undefined}
                    className={cn(
                        'flex items-center gap-2 rounded-md text-left transition-[background-color] duration-[var(--dur-fast)] [@media(hover:hover)]:hover:bg-sidebar-accent',
                        compact ? 'size-10 justify-center' : 'h-12 w-full px-2',
                    )}
                >
                    <span
                        aria-hidden
                        className="inline-flex size-8 shrink-0 items-center justify-center rounded-md bg-secondary text-sm font-semibold text-secondary-foreground"
                    >
                        {initial}
                    </span>
                    {!compact && (
                        <>
                            <span className="min-w-0 flex-1">
                                <span className="sr-only">Akun: </span>
                                <span className="block truncate text-sm font-medium">{user.name}</span>
                                <span className="block truncate text-xs text-muted-foreground">{user.roleLabel}</span>
                            </span>
                            <ChevronsUpDown className="size-4 shrink-0 text-muted-foreground" aria-hidden />
                        </>
                    )}
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent side={compact ? 'right' : 'top'} align="start" className="w-56">
                <DropdownMenuLabel className="font-normal">
                    <span className="block truncate text-sm font-medium">{user.name}</span>
                    <span className="block truncate text-xs text-muted-foreground">
                        {user.roleLabel} · {user.username}
                    </span>
                </DropdownMenuLabel>
                <DropdownMenuSeparator />
                {twoFactorRequired && (
                    <DropdownMenuItem asChild>
                        <Link href={twoFactorShow.url()} data-action="ACC-NAV-2FA">
                            <ShieldCheck className="size-4" aria-hidden />
                            Keamanan
                        </Link>
                    </DropdownMenuItem>
                )}
                {accountLinks()
                    .filter((l) => can(l.perm))
                    .map((l) =>
                        isLockedForTwoFactor(twoFactorRequired, l.action) ? (
                            <DropdownMenuItem
                                key={l.action}
                                disabled
                                data-action={l.action}
                                title={TWO_FACTOR_LOCK_REASON}
                            >
                                <l.icon className="size-4" aria-hidden />
                                {l.label}
                            </DropdownMenuItem>
                        ) : (
                            <DropdownMenuItem key={l.action} asChild>
                                <Link href={l.href} data-action={l.action}>
                                    <l.icon className="size-4" aria-hidden />
                                    {l.label}
                                </Link>
                            </DropdownMenuItem>
                        ),
                    )}
                <DropdownMenuSeparator />
                <DropdownMenuItem
                    data-action="SHELL-LOGOUT"
                    disabled={isCommitInFlight()}
                    onSelect={() => router.post(logout.url())}
                >
                    <LogOut className="size-4" aria-hidden />
                    Keluar
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** True while the on-screen keyboard covers part of the viewport (bottom navigation hides). */
function useKeyboardOpen(): boolean {
    const [open, setOpen] = useState(false);
    useEffect(() => {
        const vv = window.visualViewport;
        if (!vv) return;
        const onResize = () => setOpen(window.innerHeight - vv.height > 150);
        vv.addEventListener('resize', onResize);
        return () => vv.removeEventListener('resize', onResize);
    }, []);
    return open;
}

function useOnline(): boolean {
    const [online, setOnline] = useState(() => (typeof navigator === 'undefined' ? true : navigator.onLine));
    useEffect(() => {
        const on = () => setOnline(true);
        const off = () => setOnline(false);
        window.addEventListener('online', on);
        window.addEventListener('offline', off);
        return () => {
            window.removeEventListener('online', on);
            window.removeEventListener('offline', off);
        };
    }, []);
    return online;
}
