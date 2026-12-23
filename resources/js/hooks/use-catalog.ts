import { useCallback, useEffect, useRef, useState } from 'react';

import type { CatalogData, CatalogProduct } from '@/lib/catalog';
import { getJson } from '@/lib/http';
import { index as catalogIndex } from '@/routes/catalog';

/** docs/04 §9.9: refresh in the background when the tab regains focus after more than 2 minutes. */
const REFRESH_AFTER_MS = 2 * 60 * 1000;

async function fetchCatalog(blind: boolean): Promise<CatalogProduct[]> {
    const { data } = await getJson<CatalogData>(catalogIndex.url(blind ? { query: { for: 'count' } } : undefined));
    return data.products;
}

/**
 * The outlet catalog preloaded by the Kasir screen: loaded once, refreshed on focus after 2 minutes, after each
 * sale and on a scan miss (callers use `refresh`). The browser revalidates with the ETag, so a refresh is cheap.
 * `blind`: the catalog of the count sheet, which the server sends without `stockMilli` (blind count, BR-16).
 */
export function useCatalog({ blind = false }: { blind?: boolean } = {}) {
    const [products, setProducts] = useState<CatalogProduct[] | null>(null);
    const [failed, setFailed] = useState(false);
    const fetchedAt = useRef(0);

    const refresh = useCallback(async (): Promise<CatalogProduct[] | null> => {
        try {
            const list = await fetchCatalog(blind);
            fetchedAt.current = Date.now();
            setProducts(list);
            setFailed(false);
            return list;
        } catch {
            setFailed(true);
            return null;
        }
    }, [blind]);

    useEffect(() => {
        let alive = true;
        fetchCatalog(blind)
            .then((list) => {
                if (!alive) return;
                fetchedAt.current = Date.now();
                setProducts(list);
            })
            .catch(() => alive && setFailed(true));
        const stale = () => {
            if (document.visibilityState === 'visible' && Date.now() - fetchedAt.current > REFRESH_AFTER_MS) {
                void refresh();
            }
        };
        document.addEventListener('visibilitychange', stale);
        window.addEventListener('focus', stale);
        return () => {
            alive = false;
            document.removeEventListener('visibilitychange', stale);
            window.removeEventListener('focus', stale);
        };
    }, [blind, refresh]);

    // Load failed (offline at start): try again as soon as the connection is back.
    useEffect(() => {
        if (!failed) return;
        const retry = () => void refresh();
        window.addEventListener('online', retry);
        return () => window.removeEventListener('online', retry);
    }, [failed, refresh]);

    /** Applies a change from a server answer (RC-08 prices, available stock) until the next refresh. */
    const patch = useCallback((ids: Set<number>, change: (p: CatalogProduct) => CatalogProduct) => {
        setProducts((prev) => prev?.map((p) => (ids.has(p.id) ? change(p) : p)) ?? prev);
    }, []);

    return { products, failed, refresh, patch };
}
