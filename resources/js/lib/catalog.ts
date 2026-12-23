// The client catalog of docs/04 §9.9: lookup by exact barcode, then exact product code (IS-07, BR-19), typed
// search (IS-13, IS-14) and the sellability reasons of IS-12. Codes are strings end to end.

export type CatalogPack = { id: number; name: string; factorMilli: number };

export type CatalogProduct = {
    id: number;
    code: string;
    name: string;
    categoryId: number | null;
    unit: string;
    allowsDecimal: boolean;
    price: number;
    sellable: boolean;
    trackStock: boolean;
    /** Not sent to the count sheet (`useCatalog({ blind: true })`): the count is blind (BR-16). */
    stockMilli: number;
    photo: string | null;
    barcodes: { code: string; packId: number | null }[];
    packs: CatalogPack[];
};

export type CatalogData = { version: number | string; products: CatalogProduct[] };

export type CatalogIndex = {
    byId: Map<number, CatalogProduct>;
    byBarcode: Map<string, { product: CatalogProduct; packId: number | null }>;
    byCode: Map<string, CatalogProduct>;
    products: CatalogProduct[];
};

export function buildIndex(products: CatalogProduct[]): CatalogIndex {
    const byId = new Map<number, CatalogProduct>();
    const byBarcode = new Map<string, { product: CatalogProduct; packId: number | null }>();
    const byCode = new Map<string, CatalogProduct>();
    for (const p of products) {
        byId.set(p.id, p);
        byCode.set(p.code.toLowerCase(), p);
        for (const b of p.barcodes) byBarcode.set(b.code, { product: p, packId: b.packId });
    }
    return { byId, byBarcode, byCode, products };
}

export type Found = { product: CatalogProduct; pack: CatalogPack | null; match: 'barcode' | 'code' };

/** Exact barcode (case-sensitive), then exact internal code (case-insensitive). A scan never selects a close match. */
export function lookupCode(index: CatalogIndex, code: string): Found | null {
    const hit = index.byBarcode.get(code);
    if (hit) {
        const pack = hit.packId === null ? null : (hit.product.packs.find((k) => k.id === hit.packId) ?? null);
        return { product: hit.product, pack, match: 'barcode' };
    }
    const byCode = index.byCode.get(code.toLowerCase());
    return byCode ? { product: byCode, pack: null, match: 'code' } : null;
}

export function isPriced(p: CatalogProduct): boolean {
    return p.price > 0;
}

/** IS-12 reasons a product cannot be added; null when it can. Messages are the contract texts. */
export function unsellableReason(p: CatalogProduct): string | null {
    if (!p.sellable) return `${p.name} bukan barang jual.`;
    if (!isPriced(p)) return `${p.name} belum punya harga jual.`;
    return null;
}

/** Whether the grid lists the product: active (the catalog only has those), sellable and priced. */
export function isOnGrid(p: CatalogProduct): boolean {
    return unsellableReason(p) === null;
}

/** "Stok habis": a tracked product at or below zero while the outlet blocks negative stock (BR-14). */
export function isSoldOut(p: CatalogProduct, blocksNegative: boolean): boolean {
    return blocksNegative && p.trackStock && p.stockMilli <= 0;
}

/** IS-13/IS-14: name contains or code starts with (case-insensitive), at most 20, sellable products first. */
export function searchProducts(products: CatalogProduct[], query: string, limit = 20): CatalogProduct[] {
    const q = query.trim().toLowerCase();
    if (q.length < 2) return [];
    const hits = products.filter((p) => p.name.toLowerCase().includes(q) || p.code.toLowerCase().startsWith(q));
    hits.sort((a, b) => Number(isOnGrid(b)) - Number(isOnGrid(a)) || a.name.localeCompare(b.name, 'id'));
    return hits.slice(0, limit);
}
