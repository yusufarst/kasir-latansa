import { Minus, Plus, X } from 'lucide-react';
import { useEffect, useRef } from 'react';

import { ProductThumb } from '@/components/app/product-thumb';
import { type CartLine, lineTotal } from '@/lib/cart';
import { type CatalogProduct } from '@/lib/catalog';
import { formatMoney, formatQty } from '@/lib/format';
import { thumbUrl } from '@/lib/photo-url';
import { cn } from '@/lib/utils';

export type Highlight = { productId: number; n: number } | null;

type Props = {
    rows: { line: CartLine; product: CatalogProduct }[];
    /** Per product: the flag text under the line (stock, not sellable). */
    flags: Map<number, string>;
    /** Products whose price changed at checkout (RC-08). */
    changedPrices: Set<number>;
    highlight: Highlight;
    locked: boolean;
    thumbSize: 40 | 48;
    onInc: (productId: number) => void;
    onDec: (productId: number) => void;
    onEdit: (productId: number) => void;
    onRemove: (productId: number) => void;
    /** Products whose stock flag offers "Koreksi stok" (BR-16): the user may count and post, the outlet blocks negative stock. */
    correctable?: Set<number>;
    onCorrect?: (productId: number) => void;
};

const iconButton =
    'inline-flex size-11 shrink-0 items-center justify-center rounded-md border border-input bg-background transition-[background-color,transform] duration-[var(--dur-fast)] active:scale-[0.98] disabled:opacity-50 md:size-9 [@media(hover:hover)]:enabled:hover:bg-accent';

/** The cart lines (POS-LINE-INC/DEC/EDIT/REMOVE), shared by the desktop column and the phone sheet. */
export function CartLines({
    rows,
    flags,
    changedPrices,
    highlight,
    locked,
    thumbSize,
    onInc,
    onDec,
    onEdit,
    onRemove,
    correctable,
    onCorrect,
}: Props) {
    const refs = useRef(new Map<number, HTMLLIElement>());

    useEffect(() => {
        if (highlight) refs.current.get(highlight.productId)?.scrollIntoView({ block: 'nearest' });
    }, [highlight]);

    return (
        <ul className="divide-y">
            {rows.map(({ line, product }) => {
                const flag = flags.get(product.id);
                const flashing = highlight?.productId === product.id;
                return (
                    <li
                        key={product.id}
                        ref={(el) => {
                            if (el) refs.current.set(product.id, el);
                            else refs.current.delete(product.id);
                        }}
                        data-line={product.id}
                        className="relative grid gap-1 px-4 py-3 md:px-3"
                    >
                        {flashing && (
                            <span
                                key={highlight.n}
                                aria-hidden
                                className="flash-highlight pointer-events-none absolute inset-0 bg-highlight"
                            />
                        )}
                        <div className="relative flex items-start gap-3">
                            <ProductThumb src={product.photo ? thumbUrl(product.photo) : null} size={thumbSize} />
                            <div className="min-w-0 flex-1">
                                <p className="line-clamp-2 text-sm font-medium">{product.name}</p>
                                <p
                                    className={cn(
                                        'tabular text-caption text-muted-foreground',
                                        changedPrices.has(product.id) && 'font-semibold text-warning',
                                    )}
                                >
                                    {formatMoney(product.price)} / {product.unit}
                                    {changedPrices.has(product.id) && ' · harga baru'}
                                </p>
                            </div>
                            <p className="tabular shrink-0 text-sm font-semibold">
                                {formatMoney(lineTotal(line, product))}
                            </p>
                        </div>
                        <div className="relative flex items-center justify-between gap-1">
                            <div className="flex items-center gap-1">
                                <button
                                    type="button"
                                    data-action="POS-LINE-DEC"
                                    aria-label={`Kurangi satu ${product.name}`}
                                    disabled={locked}
                                    onClick={() => onDec(product.id)}
                                    className={iconButton}
                                >
                                    <Minus className="size-4" aria-hidden />
                                </button>
                                <button
                                    type="button"
                                    data-action="POS-LINE-EDIT"
                                    disabled={locked}
                                    onClick={() => onEdit(product.id)}
                                    className="tabular inline-flex h-11 min-w-12 items-center justify-center rounded-md border border-transparent px-2 text-sm font-semibold underline decoration-dotted underline-offset-4 md:h-9 [@media(hover:hover)]:enabled:hover:bg-accent"
                                >
                                    <span className="sr-only">Ubah jumlah {product.name}: </span>
                                    {formatQty(line.qtyMilli)}
                                </button>
                                <button
                                    type="button"
                                    data-action="POS-LINE-INC"
                                    aria-label={`Tambah satu ${product.name}`}
                                    disabled={locked}
                                    onClick={() => onInc(product.id)}
                                    className={iconButton}
                                >
                                    <Plus className="size-4" aria-hidden />
                                </button>
                            </div>
                            <button
                                type="button"
                                data-action="POS-LINE-REMOVE"
                                aria-label={`Hapus ${product.name}`}
                                disabled={locked}
                                onClick={() => onRemove(product.id)}
                                className={cn(iconButton, 'border-transparent text-muted-foreground')}
                            >
                                <X className="size-4" aria-hidden />
                            </button>
                        </div>
                        {flag && (
                            <div className="relative flex flex-wrap items-center justify-between gap-2">
                                <p role="alert" className="text-caption font-medium text-destructive">
                                    {flag}
                                </p>
                                {onCorrect && correctable?.has(product.id) && (
                                    <button
                                        type="button"
                                        data-action="POS-LINE-CORRECT"
                                        aria-label={`Koreksi stok ${product.name}`}
                                        disabled={locked}
                                        onClick={() => onCorrect(product.id)}
                                        className="inline-flex min-h-11 items-center rounded-md border border-input bg-background px-3 text-sm font-medium transition-[background-color,transform] duration-[var(--dur-fast)] active:scale-[0.98] disabled:opacity-50 md:min-h-9 [@media(hover:hover)]:enabled:hover:bg-accent"
                                    >
                                        Koreksi stok
                                    </button>
                                )}
                            </div>
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
