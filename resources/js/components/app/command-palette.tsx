import { router, usePage } from '@inertiajs/react';
import { ArrowRight, FileText, LoaderCircle, Package, Receipt, type LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

import { Command, CommandEmpty, CommandGroup, CommandInput, CommandItem, CommandList } from '@/components/ui/command';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { useIsPhone } from '@/hooks/use-media-query';
import { getJson, HttpError } from '@/lib/http';
import { accountLinks, navigation, quickActions } from '@/lib/navigation';
import { useCan } from '@/lib/permissions';
import {
    isCommitInFlight,
    isDialogOpen,
    isLockedForTwoFactor,
    isScanFieldFocused,
    OPEN_PALETTE_EVENT,
} from '@/lib/shell';
import { cn } from '@/lib/utils';
import { search as searchRoute } from '@/routes';

type RecordItem = { id: string; title: string; subtitle?: string; href: string; thumb?: string | null };
type RecordGroup = {
    key: string;
    label: string;
    total: number;
    items: RecordItem[];
    more: string | null;
    moreLabel?: string;
};
type PageItem = { key: string; label: string; href: string; icon?: LucideIcon; action: string; hint?: string };

const GROUP_ICONS: Record<string, LucideIcon> = { products: Package, sales: Receipt, documents: FileText };

/**
 * Pencarian Cepat (SCR-CMDK, COMMON-STANDARD §5.4, docs/04 §5.3). Navigasi and Tindakan are filtered
 * on the client from the user's permissions; records come from the scoped `search` route after two
 * characters and a 250 ms debounce. Nothing in the palette commits, voids, refunds or moves money.
 */
export function CommandPalette() {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    // The answer for one search term; loading is derived, so no state is set synchronously in effects.
    const [result, setResult] = useState<{ term: string; groups: RecordGroup[]; error: string | null }>({
        term: '',
        groups: [],
        error: null,
    });
    const returnFocus = useRef<HTMLElement | null>(null);
    const can = useCan();
    const isPhone = useIsPhone();
    const { twoFactorRequired } = usePage().props;

    const show = useCallback(() => {
        if (isLockedForTwoFactor(twoFactorRequired, 'CMDK-OPEN') || isDialogOpen() || isCommitInFlight()) return;
        returnFocus.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        setQuery('');
        setResult({ term: '', groups: [], error: null });
        setOpen(true);
    }, [twoFactorRequired]);

    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'k') {
                // a scanner burst is never lost (docs/04 §5.3)
                if (isLockedForTwoFactor(twoFactorRequired, 'CMDK-OPEN') || isScanFieldFocused()) return;
                e.preventDefault();
                show();
            }
        };
        window.addEventListener('keydown', onKey);
        window.addEventListener(OPEN_PALETTE_EVENT, show);
        return () => {
            window.removeEventListener('keydown', onKey);
            window.removeEventListener(OPEN_PALETTE_EVENT, show);
        };
    }, [show, twoFactorRequired]);

    const pages = useMemo<PageItem[]>(() => {
        const items: PageItem[] = [];
        for (const entry of navigation()) {
            if (can(entry.perm)) {
                items.push({
                    key: entry.href,
                    label: entry.label,
                    href: entry.href,
                    icon: entry.icon,
                    action: 'CMDK-NAV',
                });
            }
            for (const sub of entry.subs ?? []) {
                if (can(sub.perm) && sub.href !== entry.href) {
                    items.push({
                        key: sub.href,
                        label: sub.label,
                        hint: entry.label,
                        href: sub.href,
                        icon: entry.icon,
                        action: 'CMDK-NAV',
                    });
                }
            }
        }
        for (const link of accountLinks()) {
            if (can(link.perm))
                items.push({ key: link.href, label: link.label, href: link.href, icon: link.icon, action: 'CMDK-NAV' });
        }
        return items;
    }, [can]);

    const actions = useMemo<PageItem[]>(
        () =>
            quickActions()
                .filter((a) => can(a.perm))
                .map((a) => ({
                    key: `a:${a.label}`,
                    label: a.label,
                    href: a.href,
                    icon: a.icon,
                    action: 'CMDK-ACTION',
                })),
        [can],
    );

    const q = query.trim().toLowerCase();
    const filteredPages = q
        ? pages.filter((p) => `${p.label} ${p.hint ?? ''}`.toLowerCase().includes(q))
        : pages.slice(0, 6);
    const filteredActions = q ? actions.filter((a) => a.label.toLowerCase().includes(q)) : actions;

    const term = query.trim().slice(0, 64);
    const searching = open && !twoFactorRequired && term.length >= 2;
    const current = searching && result.term === term;
    const records = current ? result.groups : [];
    const error = current ? result.error : null;
    const loading = searching && !current;

    useEffect(() => {
        if (!searching) return;
        const controller = new AbortController();
        const timer = window.setTimeout(async () => {
            try {
                const { data } = await getJson<{ groups: RecordGroup[] }>(
                    searchRoute.url({ query: { q: term } }),
                    controller.signal,
                );
                setResult({ term, groups: data.groups, error: null });
            } catch (e) {
                if (e instanceof DOMException && e.name === 'AbortError') return;
                const message = e instanceof HttpError && e.status === 429 ? e.message : 'Pencarian gagal. Coba lagi.';
                setResult({ term, groups: [], error: message });
            }
        }, 250);
        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [term, searching]);

    const close = () => setOpen(false);

    const go = (href: string) => {
        setOpen(false);
        returnFocus.current = null;
        router.visit(href);
    };

    const nothing =
        q !== '' &&
        filteredPages.length === 0 &&
        filteredActions.length === 0 &&
        records.length === 0 &&
        !loading &&
        !error;

    return (
        <Dialog open={open} onOpenChange={(v) => (v ? show() : close())}>
            <DialogContent
                hideClose={!isPhone}
                closeLabel="Tutup (Esc)"
                closeAction="CMDK-CLOSE"
                aria-describedby="cmdk-desc"
                className={cn(
                    'gap-0 overflow-hidden p-0',
                    isPhone
                        ? 'top-0 left-0 h-dvh max-w-none translate-x-0 translate-y-0 rounded-none border-0'
                        : 'top-[12vh] translate-y-0 sm:max-w-[640px]',
                )}
                onCloseAutoFocus={(e) => {
                    e.preventDefault();
                    returnFocus.current?.focus();
                }}
            >
                <DialogTitle className="sr-only">Pencarian Cepat</DialogTitle>
                <DialogDescription id="cmdk-desc" className="sr-only">
                    Cari halaman, tindakan, produk, atau nomor transaksi. Panah atas dan bawah untuk memilih, Enter
                    untuk membuka, Esc untuk menutup.
                </DialogDescription>
                <Command shouldFilter={false} loop className={cn(isPhone && 'pt-12')}>
                    <CommandInput
                        data-action="CMDK-QUERY"
                        value={query}
                        onValueChange={setQuery}
                        placeholder="Cari halaman, tindakan, produk, atau nomor transaksi"
                        aria-label="Cari halaman, tindakan, produk, atau nomor transaksi"
                        autoComplete="off"
                        enterKeyHint="go"
                        maxLength={64}
                    />
                    <CommandList className={cn(isPhone && 'max-h-none flex-1')}>
                        {nothing && <CommandEmpty>Tidak ada hasil untuk "{query.trim()}"</CommandEmpty>}
                        {filteredPages.length > 0 && (
                            <CommandGroup heading="Navigasi">
                                {filteredPages.map((p) => (
                                    <CommandItem
                                        key={p.key}
                                        value={`nav ${p.key}`}
                                        data-action={p.action}
                                        onSelect={() => go(p.href)}
                                    >
                                        {p.icon && <p.icon />}
                                        <span className="flex-1 truncate">{p.label}</span>
                                        {p.hint && <span className="text-xs text-muted-foreground">{p.hint}</span>}
                                    </CommandItem>
                                ))}
                            </CommandGroup>
                        )}
                        {filteredActions.length > 0 && (
                            <CommandGroup heading="Tindakan">
                                {filteredActions.map((a) => (
                                    <CommandItem
                                        key={a.key}
                                        value={a.key}
                                        data-action={a.action}
                                        onSelect={() => go(a.href)}
                                    >
                                        {a.icon && <a.icon />}
                                        <span className="flex-1 truncate">{a.label}</span>
                                    </CommandItem>
                                ))}
                            </CommandGroup>
                        )}
                        {records.map((g) => {
                            const Icon = GROUP_ICONS[g.key] ?? FileText;
                            return (
                                <CommandGroup key={g.key} heading={g.label}>
                                    {g.items.map((r) => (
                                        <CommandItem
                                            key={`${g.key}:${r.id}`}
                                            value={`${g.key}:${r.id}`}
                                            data-action="CMDK-RECORD"
                                            onSelect={() => go(r.href)}
                                        >
                                            {r.thumb ? (
                                                <img
                                                    src={r.thumb}
                                                    alt=""
                                                    width={32}
                                                    height={32}
                                                    loading="lazy"
                                                    className="size-8 rounded-[6px] border object-cover"
                                                />
                                            ) : (
                                                <Icon />
                                            )}
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate">{r.title}</span>
                                                {r.subtitle && (
                                                    <span className="tabular block truncate text-xs text-muted-foreground">
                                                        {r.subtitle}
                                                    </span>
                                                )}
                                            </span>
                                        </CommandItem>
                                    ))}
                                    {g.more && (
                                        <CommandItem
                                            value={`${g.key}:more`}
                                            data-action="CMDK-MORE"
                                            onSelect={() => go(g.more as string)}
                                            className="text-primary"
                                        >
                                            <ArrowRight className="text-primary" />
                                            <span>
                                                Lihat semua di {g.moreLabel ?? g.label} ({g.total})
                                            </span>
                                        </CommandItem>
                                    )}
                                </CommandGroup>
                            );
                        })}
                        {loading && (
                            <div
                                className="flex items-center gap-2 px-3 py-3 text-sm text-muted-foreground"
                                role="status"
                            >
                                <LoaderCircle className="size-4 animate-spin" aria-hidden /> Mencari…
                            </div>
                        )}
                        {error && (
                            <div className="px-3 py-3 text-sm text-destructive" role="alert">
                                {error}
                            </div>
                        )}
                    </CommandList>
                </Command>
            </DialogContent>
        </Dialog>
    );
}
