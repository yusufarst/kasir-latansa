import { useCallback, useEffect, useRef, useState } from 'react';

import { addedValue, countedError, countedMilli } from '@/lib/counting';
import { HttpError, requestJson } from '@/lib/http';
import { qtyToInput } from '@/lib/qty';
import { newUuid } from '@/lib/uuid';
import { destroy, upsert } from '@/routes/stock/counts/lines';

/** The product a count line stands for; quantities in thousandths of its base unit (BR-02). */
export type SheetProduct = {
    productId: number;
    code: string;
    name: string;
    photo: string | null;
    unit: string;
    allowsDecimal: boolean;
};

/** A line as the count sheet page receives it (StockCountController::show). */
export type ServerLine = SheetProduct & {
    id: number;
    countedMilli: number;
    version: number;
    countedAt: string;
    counter: string;
    /** KASIR-DEF-006: another document counted the product after this line was saved; it must be counted again. */
    recounted: boolean;
};

export const RECOUNTED = 'Sudah dihitung ulang di dokumen lain. Hitung lagi, lalu isi jumlahnya.';

/**
 * `saved`: the server holds what is typed. `dirty`: typed, not sent yet. `saving`: a request is under way.
 * `retry`: the request got no answer, the same one is sent again (RC-01). `stale`: another counter changed
 * the line (STALE_VERSION). `error`: refused with a message. `new`: a row waiting for its first quantity.
 */
export type RowStatus = 'saved' | 'dirty' | 'saving' | 'retry' | 'stale' | 'error' | 'new';

export type SheetRow = SheetProduct & {
    lineId: number | null;
    version: number | null;
    /** The quantity as typed ("47", "1,25"). */
    value: string;
    savedMilli: number | null;
    status: RowStatus;
    error: string | null;
    savedAt: string | null;
    counter: string | null;
    /** The request being retried: the same key and body until the server answers (CS-04, RC-01). */
    attempt: { uuid: string; qty: number; version: number | null } | null;
};

/** The reply carries no system quantity: the count is blind (BR-16). */
type UpsertReply = { line_id: number; counted_qty_milli: number; version: number };

export type SheetNotice = { kind: 'stale' | 'state' | 'session'; text: string };

const DEBOUNCE_MS = 500;
const RETRY_BASE_MS = 2000;
const RETRY_MAX_MS = 15_000;

export function rowFromLine(l: ServerLine): SheetRow {
    return {
        productId: l.productId,
        code: l.code,
        name: l.name,
        photo: l.photo,
        unit: l.unit,
        allowsDecimal: l.allowsDecimal,
        lineId: l.id,
        version: l.version,
        value: qtyToInput(l.countedMilli),
        // A recounted line saves again even with the same quantity: the server then takes a new snapshot.
        savedMilli: l.recounted ? null : l.countedMilli,
        status: l.recounted ? 'error' : 'saved',
        error: l.recounted ? RECOUNTED : null,
        savedAt: l.countedAt,
        counter: l.counter,
        attempt: null,
    };
}

/**
 * The saving engine of the count sheet (COUNT-SCAN, COUNT-QTY, COUNT-REMOVE; BR-16, FT-EDIT-01): every product is
 * one line saved on its own with the version it loaded, typing is debounced for 500 ms, a scan saves at once, and
 * a request without an answer is retried with the same key and body, so a lost response never turns into a
 * conflict with oneself. A conflict (STALE_VERSION) writes nothing and keeps what the user typed.
 */
export function useCountSheet(countId: number, initial: ServerLine[], me: string) {
    const [rows, setRows] = useState<SheetRow[]>(() => initial.map(rowFromLine));
    const [notice, setNotice] = useState<SheetNotice | null>(null);
    const ref = useRef(rows);
    const inflight = useRef(new Set<number>());
    const debounce = useRef(new Map<number, number>());
    const retries = useRef(new Map<number, { timer: number; tries: number }>());
    const saveRef = useRef<(productId: number) => Promise<void>>(async () => undefined);

    const commit = useCallback((next: SheetRow[]) => {
        ref.current = next;
        setRows(next);
    }, []);

    const patch = useCallback(
        (productId: number, change: Partial<SheetRow>) => {
            commit(ref.current.map((r) => (r.productId === productId ? { ...r, ...change } : r)));
        },
        [commit],
    );

    const clearTimers = (productId: number) => {
        window.clearTimeout(debounce.current.get(productId));
        debounce.current.delete(productId);
        window.clearTimeout(retries.current.get(productId)?.timer);
    };

    const save = useCallback(
        async (productId: number): Promise<void> => {
            const row = ref.current.find((r) => r.productId === productId);
            if (!row || inflight.current.has(productId)) return;
            clearTimers(productId);

            let attempt = row.attempt;
            if (attempt === null) {
                const problem = countedError(row.value, row.allowsDecimal);
                if (problem !== null) {
                    if (row.status !== 'new' || row.value.trim() !== '')
                        patch(productId, { status: 'error', error: problem });
                    return;
                }
                const qty = countedMilli(row.value, row.allowsDecimal) as number;
                if (row.lineId !== null && qty === row.savedMilli) {
                    patch(productId, { status: 'saved', error: null });
                    return;
                }
                attempt = { uuid: newUuid(), qty, version: row.version };
            }

            inflight.current.add(productId);
            patch(productId, { attempt, status: 'saving', error: null });
            try {
                const { data } = await requestJson<UpsertReply>('PUT', upsert.url(countId), {
                    client_uuid: attempt.uuid,
                    product_id: productId,
                    counted_qty_milli: attempt.qty,
                    version: attempt.version,
                });
                inflight.current.delete(productId);
                retries.current.delete(productId);
                const now = ref.current.find((r) => r.productId === productId);
                if (!now) return; // removed while saving
                const typed = countedMilli(now.value, now.allowsDecimal);
                const settled = typed === data.counted_qty_milli;
                patch(productId, {
                    lineId: data.line_id,
                    version: data.version,
                    savedMilli: data.counted_qty_milli,
                    attempt: null,
                    savedAt: new Date().toISOString(),
                    counter: me,
                    status: settled ? 'saved' : typed === null ? 'error' : 'dirty',
                    error: typed === null ? 'Jumlah tidak valid.' : null,
                });
                // The user typed again while this request was under way: save the newer quantity.
                if (!settled && typed !== null) void saveRef.current(productId);
            } catch (e) {
                inflight.current.delete(productId);
                if (e instanceof HttpError) {
                    if (e.code === 'STALE_VERSION') {
                        retries.current.delete(productId);
                        patch(productId, { status: 'stale', attempt: null, error: e.message });
                        setNotice({ kind: 'stale', text: e.message });
                        return;
                    }
                    if (e.code === 'DOCUMENT_STATE') {
                        retries.current.delete(productId);
                        patch(productId, { status: 'error', attempt: null, error: e.message });
                        setNotice({ kind: 'state', text: e.message });
                        return;
                    }
                    if (e.status === 401 || e.status === 419) {
                        // The same request is kept; it is sent again once the user has signed in (RC-03).
                        patch(productId, { status: 'retry' });
                        setNotice({
                            kind: 'session',
                            text: 'Sesi berakhir. Muat ulang halaman dan masuk lagi. Hitungan yang belum tersimpan tidak hilang di layar ini.',
                        });
                        return;
                    }
                    if (e.status >= 400 && e.status < 500 && e.status !== 408 && e.status !== 429) {
                        retries.current.delete(productId);
                        const fields = (e.body?.fields ?? {}) as Record<string, string[] | string>;
                        const first = fields.counted_qty_milli ?? fields.product_id;
                        const text = Array.isArray(first) ? first[0] : first;
                        patch(productId, { status: 'error', attempt: null, error: text ?? e.message });
                        return;
                    }
                }
                // No answer or a server error: keep the request and send it again with back-off (RC-01, RC-07).
                const tries = (retries.current.get(productId)?.tries ?? 0) + 1;
                const delay = Math.min(RETRY_BASE_MS * 2 ** (tries - 1), RETRY_MAX_MS);
                patch(productId, { status: 'retry' });
                retries.current.set(productId, {
                    tries,
                    timer: window.setTimeout(() => void saveRef.current(productId), delay),
                });
            }
        },
        [countId, me, patch],
    );

    useEffect(() => {
        saveRef.current = save;
    }, [save]);

    // The connection is back: send what waited.
    useEffect(() => {
        const again = () => {
            for (const r of ref.current) if (r.status === 'retry') void saveRef.current(r.productId);
        };
        window.addEventListener('online', again);
        return () => window.removeEventListener('online', again);
    }, []);

    useEffect(() => {
        const timers = debounce.current;
        const waiting = retries.current;
        return () => {
            for (const t of timers.values()) window.clearTimeout(t);
            for (const r of waiting.values()) window.clearTimeout(r.timer);
        };
    }, []);

    /** COUNT-QTY: the typed quantity, saved after 500 ms without typing. */
    const setValue = (productId: number, value: string) => {
        patch(productId, {
            value,
            status: inflight.current.has(productId) ? 'saving' : 'dirty',
            error: null,
        });
        window.clearTimeout(debounce.current.get(productId));
        debounce.current.set(
            productId,
            window.setTimeout(() => void saveRef.current(productId), DEBOUNCE_MS),
        );
    };

    /** Blur or Enter: do not wait for the pause. */
    const flush = (productId: number) => {
        const row = ref.current.find((r) => r.productId === productId);
        if (!row || row.status === 'saved' || row.status === 'stale') return;
        void save(productId);
    };

    /** COUNT-SCAN: +1 (or + the pack) on the line, creating it when absent; saved at once. Returns the new value. */
    const addScan = (product: SheetProduct, stepMilli: number): string => {
        const existing = ref.current.find((r) => r.productId === product.productId);
        if (existing) {
            const value = addedValue(existing.value, existing.allowsDecimal, stepMilli);
            patch(product.productId, {
                value,
                status: inflight.current.has(product.productId) ? 'saving' : 'dirty',
                error: null,
            });
            void save(product.productId);
            return value;
        }
        const value = addedValue('', product.allowsDecimal, stepMilli);
        commit([
            {
                ...product,
                lineId: null,
                version: null,
                value,
                savedMilli: null,
                status: 'dirty',
                error: null,
                savedAt: null,
                counter: null,
                attempt: null,
            },
            ...ref.current,
        ]);
        void save(product.productId);
        return value;
    };

    /** ITEM-COUNT: a row waiting for its first quantity; it becomes a line once a quantity is typed. */
    const addEmpty = (product: SheetProduct) => {
        if (ref.current.some((r) => r.productId === product.productId)) return;
        commit([
            {
                ...product,
                lineId: null,
                version: null,
                value: '',
                savedMilli: null,
                status: 'new',
                error: null,
                savedAt: null,
                counter: null,
                attempt: null,
            },
            ...ref.current,
        ]);
    };

    /** COUNT-REMOVE: deletes the line on the server (a row never saved is just dropped). Returns the removed row. */
    const remove = async (productId: number): Promise<SheetRow | null> => {
        const row = ref.current.find((r) => r.productId === productId);
        if (!row) return null;
        if (row.lineId !== null) {
            await requestJson('DELETE', destroy.url({ count: countId, line: row.lineId }), { client_uuid: newUuid() });
        }
        clearTimers(productId);
        retries.current.delete(productId);
        commit(ref.current.filter((r) => r.productId !== productId));
        return row;
    };

    /** The undo of COUNT-REMOVE saves the line again as a new one. */
    const restore = (row: SheetRow) => {
        if (ref.current.some((r) => r.productId === row.productId)) return;
        commit([
            { ...row, lineId: null, version: null, savedMilli: null, status: 'dirty', error: null, attempt: null },
            ...ref.current,
        ]);
        void save(row.productId);
    };

    /** After a reload of the page: take what the server holds, keep what is still being typed or saved here. */
    const mergeServer = (lines: ServerLine[]) => {
        const local = new Map(ref.current.map((r) => [r.productId, r]));
        const keep = (r: SheetRow | undefined) =>
            r !== undefined && (r.status === 'dirty' || r.status === 'saving' || r.status === 'retry');
        const merged = lines.map((l) => {
            const mine = local.get(l.productId);
            return keep(mine) ? { ...(mine as SheetRow), lineId: (mine as SheetRow).lineId ?? l.id } : rowFromLine(l);
        });
        const unsaved = ref.current.filter((r) => r.lineId === null && !lines.some((l) => l.productId === r.productId));
        commit([...unsaved, ...merged]);
        setNotice((n) => (n?.kind === 'stale' ? null : n));
    };

    const dismissNotice = () => setNotice(null);

    return {
        rows,
        notice,
        dismissNotice,
        setValue,
        flush,
        addScan,
        addEmpty,
        remove,
        restore,
        mergeServer,
        /** Every row is on the server as typed. */
        allSaved: rows.length > 0 && rows.every((r) => r.status === 'saved'),
        saving: rows.some((r) => r.status === 'saving' || r.status === 'dirty'),
        retrying: rows.some((r) => r.status === 'retry'),
        lastSaved: rows.reduce<string | null>(
            (latest, r) =>
                r.savedAt !== null && (latest === null || Date.parse(r.savedAt) > Date.parse(latest))
                    ? r.savedAt
                    : latest,
            null,
        ),
    };
}
