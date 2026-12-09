import { ScanBarcode } from 'lucide-react';
import { type KeyboardEvent, type RefObject, useEffect, useId, useState } from 'react';

import { Input } from '@/components/ui/input';
import { type CatalogProduct, isOnGrid, searchProducts, unsellableReason } from '@/lib/catalog';
import { formatMoney, formatQty } from '@/lib/format';
import { cn } from '@/lib/utils';

const SEARCH_PAUSE_MS = 300;

export type FieldMessage = { text: string; tone: 'error' | 'warning' | 'info' };

type Props = {
    inputRef: RefObject<HTMLInputElement | null>;
    products: CatalogProduct[];
    disabled: boolean;
    disabledReason: string | null;
    scannerAttached: boolean;
    /** The hint under an empty field, e.g. "Scan barang pertama." */
    hint: string | null;
    message: FieldMessage | null;
    /** Enter on typed text: true when an exact code or barcode was found and added. */
    onExact: (text: string) => boolean;
    /** Enter on typed text with no exact match and no search result: the server lookup and IS-11 path. */
    onMiss: (text: string) => void;
    onPick: (product: CatalogProduct) => void;
    onTyping: () => void;
    /** POS-MULTIPLIER (IS-10): the quantity of the next add, in thousandths, while one is pending. */
    multiplier: number | null;
    /** Typed text ending in `*`: true when it was a multiplier attempt (set or refused) and must leave the field. */
    onTypedMultiplier: (text: string) => boolean;
    onClearMultiplier: () => void;
};

/**
 * The one scan field of the screen (IS-03): focused on load and after each add, typed text searches after a
 * 300 ms pause (IS-14), Enter on an exact code adds, results never add until one is chosen (IS-13).
 */
export function ScanField({
    inputRef,
    products,
    disabled,
    disabledReason,
    scannerAttached,
    hint,
    message,
    onExact,
    onMiss,
    onPick,
    onTyping,
    multiplier,
    onTypedMultiplier,
    onClearMultiplier,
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

    const results = closed || text.trim().length < 2 ? [] : searchProducts(products, query);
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
        } else if (e.key === 'Escape' && multiplier !== null) {
            e.stopPropagation();
            onClearMultiplier();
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
            const found = searchProducts(products, typed);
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
                    data-action="POS-SCAN"
                    role="combobox"
                    aria-label="Scan barcode atau cari produk"
                    aria-expanded={open}
                    aria-controls={open ? listId : undefined}
                    aria-activedescendant={open && active >= 0 ? `${listId}-${active}` : undefined}
                    aria-autocomplete="list"
                    placeholder="Scan barcode atau cari produk"
                    value={text}
                    disabled={disabled}
                    onChange={(e) => {
                        const typed = e.target.value;
                        if (typed.endsWith('*') && onTypedMultiplier(typed)) {
                            setText('');
                            return;
                        }
                        setText(typed);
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

            {multiplier !== null && (
                <button
                    type="button"
                    data-action="POS-MULTIPLIER"
                    data-testid="multiplier-chip"
                    aria-label={`Jumlah scan berikutnya ${formatQty(multiplier)}. Ketuk untuk menghapus.`}
                    onMouseDown={(e) => e.preventDefault()}
                    onClick={onClearMultiplier}
                    className="tabular mt-1.5 inline-flex min-h-8 items-center rounded-full border border-primary bg-secondary px-3 text-sm font-semibold text-primary pointer-coarse:min-h-11"
                >
                    x{formatQty(multiplier)}
                </button>
            )}
            {disabled && disabledReason && (
                <p className="text-caption mt-1.5 text-muted-foreground">{disabledReason}</p>
            )}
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
                    {results.map((p, i) => {
                        const reason = unsellableReason(p);
                        return (
                            <button
                                key={p.id}
                                id={`${listId}-${i}`}
                                type="button"
                                role="option"
                                aria-selected={i === active}
                                data-action="POS-SEARCH-PICK"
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
                                    <span className="text-caption block text-muted-foreground">{reason ?? p.code}</span>
                                </span>
                                <span
                                    className={cn('tabular shrink-0 text-sm', !isOnGrid(p) && 'text-muted-foreground')}
                                >
                                    {p.price > 0 ? formatMoney(p.price) : '—'}
                                </span>
                            </button>
                        );
                    })}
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
