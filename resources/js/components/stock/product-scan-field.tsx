import { ScanBarcode } from 'lucide-react';
import { type KeyboardEvent, type RefObject, useEffect, useId, useState } from 'react';

import { Input } from '@/components/ui/input';
import type { CatalogProduct } from '@/lib/catalog';
import { formatQtyUnit } from '@/lib/format';
import { cn } from '@/lib/utils';

const SEARCH_PAUSE_MS = 300;

export type FieldMessage = { text: string; tone: 'error' | 'warning' | 'info' };

/** IS-13/IS-14 for stock screens: name contains or code starts with (case-insensitive), at most 20, by name. */
export function searchStockProducts(products: CatalogProduct[], query: string, limit = 20): CatalogProduct[] {
    const q = query.trim().toLowerCase();
    if (q.length < 2) return [];
    return products
        .filter((p) => p.name.toLowerCase().includes(q) || p.code.toLowerCase().startsWith(q))
        .sort((a, b) => a.name.localeCompare(b.name, 'id'))
        .slice(0, limit);
}

type Props = {
    inputRef: RefObject<HTMLInputElement | null>;
    /** The products this screen can work with (stock-tracked ones). */
    products: CatalogProduct[];
    disabled: boolean;
    scannerAttached: boolean;
    hint: string | null;
    message: FieldMessage | null;
    /** Enter on typed text: true when an exact code or barcode was found and used. */
    onExact: (text: string) => boolean;
    /** Enter on typed text with neither an exact match nor a search result. */
    onMiss: (text: string) => void;
    onPick: (product: CatalogProduct) => void;
    onTyping: () => void;
    /** data-action ID of the field and its results (contract: RCV-SCAN). */
    action: string;
    /** The field's label and placeholder; "Scan atau cari produk" unless the contract names another one. */
    label?: string;
    /** Results show the balance, except on a count where the system quantity stays hidden (docs/04 J-11). */
    showStock?: boolean;
};

/**
 * The one scan field of a stock entry screen (IS-03): typed text searches after a 300 ms pause (IS-14), Enter on
 * an exact code adds, results never add until one is chosen (IS-13).
 */
export function ProductScanField({
    inputRef,
    products,
    disabled,
    scannerAttached,
    hint,
    message,
    onExact,
    onMiss,
    onPick,
    onTyping,
    action,
    label = 'Scan atau cari produk',
    showStock = true,
}: Props) {
    const listId = useId();
    const [text, setText] = useState('');
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(-1);
    const [closed, setClosed] = useState(false);

    useEffect(() => {
        const id = window.setTimeout(() => {
            setQuery(text);
            setActive(-1);
            setClosed(false);
        }, SEARCH_PAUSE_MS);
        return () => window.clearTimeout(id);
    }, [text]);

    const results = closed || text.trim().length < 2 ? [] : searchStockProducts(products, query);
    const showEmpty = !closed && query.trim().length >= 2 && text === query && results.length === 0;
    const open = results.length > 0;

    // A new message under the field selects its text so the next scan replaces it (IS-09).
    useEffect(() => {
        if (message?.tone === 'error' || message?.tone === 'warning') inputRef.current?.select();
    }, [message, inputRef]);

    const pick = (p: CatalogProduct) => {
        setText('');
        setQuery('');
        setActive(-1);
        onPick(p);
    };

    const onKeyDown = (e: KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowDown' && open) {
            e.preventDefault();
            setActive((a) => (a + 1) % results.length);
        } else if (e.key === 'ArrowUp' && open) {
            e.preventDefault();
            setActive((a) => (a <= 0 ? results.length - 1 : a - 1));
        } else if (e.key === 'Escape' && (open || text !== '')) {
            e.stopPropagation();
            setClosed(true);
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const typed = text.trim();
            if (typed === '') return;
            if (open && active >= 0) {
                pick(results[active]);
                return;
            }
            if (onExact(typed)) {
                setText('');
                setQuery('');
                return;
            }
            const found = searchStockProducts(products, typed);
            if (found.length > 0) {
                setQuery(typed);
                setClosed(false);
                setActive(0);
            } else {
                onMiss(typed);
            }
        }
    };

    return (
        <div className="relative">
            <div className="relative">
                <ScanBarcode
                    className="pointer-events-none absolute top-1/2 left-3 size-5 -translate-y-1/2 text-muted-foreground"
                    aria-hidden
                />
                <Input
                    ref={inputRef}
                    data-scan-field
                    data-action={action}
                    role="combobox"
                    aria-label={label}
                    aria-expanded={open}
                    aria-controls={open ? listId : undefined}
                    aria-activedescendant={open && active >= 0 ? `${listId}-${active}` : undefined}
                    aria-autocomplete="list"
                    placeholder={label}
                    value={text}
                    disabled={disabled}
                    onChange={(e) => {
                        setText(e.target.value);
                        onTyping();
                    }}
                    onKeyDown={onKeyDown}
                    maxLength={64}
                    inputMode={scannerAttached ? 'none' : 'search'}
                    enterKeyHint="search"
                    autoComplete="off"
                    autoCapitalize="none"
                    spellCheck={false}
                    className="h-11 pl-10 md:h-10"
                />
            </div>

            {!disabled && message && (
                <p
                    role="status"
                    className={cn(
                        'mt-1.5 text-sm',
                        message.tone === 'error' && 'text-destructive',
                        message.tone === 'warning' && 'text-warning',
                        message.tone === 'info' && 'text-muted-foreground',
                    )}
                >
                    {message.text}
                </p>
            )}
            {!disabled && !message && hint && !open && (
                <p className="text-caption mt-1.5 text-muted-foreground">{hint}</p>
            )}

            {open && (
                <div
                    id={listId}
                    role="listbox"
                    aria-label="Hasil pencarian"
                    className="absolute inset-x-0 top-full z-20 mt-1 max-h-[60dvh] overflow-y-auto rounded-lg border bg-popover shadow-overlay"
                >
                    {results.map((p, i) => (
                        <button
                            key={p.id}
                            id={`${listId}-${i}`}
                            type="button"
                            role="option"
                            aria-selected={i === active}
                            data-action={action}
                            tabIndex={-1}
                            onMouseDown={(e) => e.preventDefault()}
                            onClick={() => pick(p)}
                            className={cn(
                                'flex min-h-12 w-full items-center justify-between gap-3 border-b px-3 py-2 text-left last:border-b-0 [@media(hover:hover)]:hover:bg-accent',
                                i === active && 'bg-accent',
                            )}
                        >
                            <span className="min-w-0">
                                <span className="block truncate text-sm font-medium">{p.name}</span>
                                <span className="text-caption block text-muted-foreground">{p.code}</span>
                            </span>
                            {showStock && (
                                <span className="tabular shrink-0 text-sm text-muted-foreground">
                                    {formatQtyUnit(p.stockMilli, p.unit)}
                                </span>
                            )}
                        </button>
                    ))}
                </div>
            )}
            {showEmpty && (
                <p role="status" className="mt-1.5 text-sm text-muted-foreground">
                    Tidak ada hasil untuk &ldquo;{query.trim()}&rdquo;.
                </p>
            )}
        </div>
    );
}
