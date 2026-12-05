import { Package } from 'lucide-react';
import { useState } from 'react';

import { type CatalogProduct, isOnGrid, isSoldOut } from '@/lib/catalog';
import { formatMoney, formatQty, formatQtyUnit } from '@/lib/format';
import { cardUrl } from '@/lib/photo-url';
import { cn } from '@/lib/utils';

export type Category = { id: number; name: string };

const GRID_LIMIT = 200;

export function CategoryChips({
    categories,
    selected,
    onSelect,
}: {
    categories: Category[];
    selected: number | null;
    onSelect: (id: number | null) => void;
}) {
    const chip = (id: number | null, label: string) => (
        <button
            key={id ?? 'all'}
            type="button"
            data-action="POS-CATEGORY"
            aria-pressed={selected === id}
            onClick={() => onSelect(id)}
            className={cn(
                'inline-flex min-h-11 shrink-0 items-center rounded-full border px-4 text-sm font-medium transition-[background-color,border-color,color] duration-[var(--dur-fast)] md:min-h-9',
                selected === id
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'border-input bg-background text-foreground [@media(hover:hover)]:hover:bg-accent',
            )}
        >
            {label}
        </button>
    );

    return (
        <div role="group" aria-label="Kategori" className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 md:mx-0 md:px-0">
            {chip(null, 'Semua')}
            {categories.map((c) => chip(c.id, c.name))}
        </div>
    );
}

function CardImage({ sha }: { sha: string | null }) {
    const [failed, setFailed] = useState(false);
    // A fixed 4:3 box, so the grid never shifts while images load (COMMON-STANDARD §3.7).
    return (
        <span className="relative block aspect-[4/3] w-full overflow-hidden rounded-[6px] border bg-muted">
            {sha && !failed ? (
                <img
                    src={cardUrl(sha)}
                    alt=""
                    width={320}
                    height={240}
                    loading="lazy"
                    decoding="async"
                    onError={() => setFailed(true)}
                    className="absolute inset-0 size-full object-cover"
                />
            ) : (
                <span
                    data-placeholder
                    className="absolute inset-0 flex items-center justify-center text-muted-foreground"
                    aria-hidden
                >
                    <Package className="size-8" />
                </span>
            )}
        </span>
    );
}

/** POS-CATALOG-ADD cards: active, sellable, priced products of the chosen category. */
export function ProductGrid({
    products,
    category,
    inCart,
    blocksNegative,
    disabled,
    onAdd,
}: {
    products: CatalogProduct[];
    category: number | null;
    inCart: Map<number, number>;
    blocksNegative: boolean;
    disabled: boolean;
    onAdd: (p: CatalogProduct) => void;
}) {
    const shown = products.filter((p) => isOnGrid(p) && (category === null || p.categoryId === category));
    const limited = shown.slice(0, GRID_LIMIT);

    if (shown.length === 0) {
        return <p className="py-8 text-center text-sm text-muted-foreground">Belum ada barang di kategori ini.</p>;
    }

    return (
        <>
            <ul className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4">
                {limited.map((p) => {
                    const soldOut = isSoldOut(p, blocksNegative);
                    const qty = inCart.get(p.id) ?? 0;
                    return (
                        <li key={p.id} className="min-w-0">
                            <button
                                type="button"
                                data-action="POS-CATALOG-ADD"
                                data-product-id={p.id}
                                disabled={disabled || soldOut}
                                onClick={() => onAdd(p)}
                                className={cn(
                                    'flex h-full w-full flex-col gap-1.5 rounded-lg border bg-card p-2 text-left transition-[background-color,border-color,transform] duration-[var(--dur-fast)] active:scale-[0.98] disabled:opacity-60',
                                    qty > 0 && 'border-primary',
                                    '[@media(hover:hover)]:enabled:hover:bg-accent',
                                )}
                            >
                                <CardImage sha={p.photo} />
                                <span className="line-clamp-2 min-h-10 text-sm font-medium">
                                    <span className="sr-only">Tambah </span>
                                    {p.name}
                                </span>
                                <span className="tabular text-sm font-semibold">{formatMoney(p.price)}</span>
                                <span className="tabular text-caption text-muted-foreground">
                                    {soldOut
                                        ? 'Stok habis'
                                        : p.trackStock
                                          ? `Stok ${formatQtyUnit(p.stockMilli, p.unit)}`
                                          : 'Tanpa stok'}
                                </span>
                                {qty > 0 && (
                                    <span data-in-cart className="tabular text-caption font-semibold text-primary">
                                        di keranjang {formatQty(qty)}
                                    </span>
                                )}
                            </button>
                        </li>
                    );
                })}
            </ul>
            {shown.length > limited.length && (
                <p className="py-4 text-center text-sm text-muted-foreground">
                    Menampilkan {limited.length} dari {shown.length} barang. Ketik nama di kolom cari untuk barang
                    lainnya.
                </p>
            )}
        </>
    );
}
