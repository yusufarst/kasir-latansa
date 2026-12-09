import { Head, Link, usePage } from '@inertiajs/react';
import { CircleCheck, X } from 'lucide-react';
import { useCallback, useEffect, useId, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { toast } from 'sonner';

import { ActionBar } from '@/components/app/action-bar';
import { Field, focusFirstError } from '@/components/app/field';
import { ListFailed, ListLoading } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
import { MoneyInput } from '@/components/pos/money-input';
import { QregDialog } from '@/components/qreg/qreg-dialog';
import { Banner, selectClass } from '@/components/stock/banner';
import { type FieldMessage, ProductScanField } from '@/components/stock/product-scan-field';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useCatalog } from '@/hooks/use-catalog';
import { useOnline } from '@/hooks/use-online';
import { type ScanEvent, useScanner } from '@/hooks/use-scanner';
import { buildIndex, type CatalogProduct, lookupCode } from '@/lib/catalog';
import { CommitSession, type CommitOutcome, type StatusReply } from '@/lib/commit';
import { loadDevice, safeStorage } from '@/lib/device';
import { formatMoney, formatQtyUnit } from '@/lib/format';
import { HttpError, requestJson } from '@/lib/http';
import { useCan } from '@/lib/permissions';
import type { QregCategory, QregReply, QregUnit } from '@/lib/quick-register';
import {
    addOne,
    allowsDecimalQty,
    baseMilli,
    costError,
    draftKey,
    EMPTY_DRAFT,
    hasContent,
    lineValue,
    MAX_LINES,
    packOf,
    parseDraft,
    qtyError,
    type ReceiveDraft,
    type ReceiveLine,
    serializeDraft,
    toRequestLines,
    unitName,
} from '@/lib/receiving';
import { normalizeCode } from '@/lib/scanner';
import { isDialogOpen } from '@/lib/shell';
import { playSound } from '@/lib/sound';
import { newUuid } from '@/lib/uuid';
import { show as documentShow } from '@/routes/stock/documents';
import { store } from '@/routes/stock/receive';

type Props = {
    outlet: { id: number; name: string };
    suppliers: string[];
    /** The unit and category lists of the quick registration dialog; null without products.manage (RCV-REGISTER). */
    qreg: { units: QregUnit[]; categories: QregCategory[] } | null;
};

type StoreBody = {
    supplier_name?: string;
    reference_no?: string;
    lines: ReturnType<typeof toRequestLines>;
};
type StoreReply = { document_id: number; number: string; products: number; replayed: boolean };

const IGNORED_MS = 4000;

type ServerErrors = Record<string, string>;

/** The commit session of C-04; other commits repeat the idempotent request to learn an unknown outcome (RC-01). */
function createSession(onUuid: (uuid: string | null) => void, uuid: string | null) {
    const memo: { body: StoreBody | null } = { body: null };
    const session = new CommitSession<StoreBody, StoreReply>(
        {
            send: async (key, body, signal) => {
                memo.body = body;
                const { data } = await requestJson<StoreReply>(
                    'POST',
                    store.url(),
                    { client_uuid: key, ...body },
                    { signal },
                );
                return data;
            },
            status: async (key) => {
                if (memo.body === null) throw new Error('No body to repeat');
                try {
                    const { data } = await requestJson<StoreReply>('POST', store.url(), {
                        client_uuid: key,
                        ...memo.body,
                    });
                    return { recorded: true, result: data } as StatusReply<StoreReply>;
                } catch (e) {
                    if (e instanceof HttpError && e.status >= 400 && e.status < 500) return { recorded: false };
                    throw e;
                }
            },
            newUuid,
            onUuid,
        },
        uuid,
    );
    /** The body a later status check repeats, for a draft restored after a reload. */
    return Object.assign(session, {
        remember(body: StoreBody) {
            memo.body = body;
        },
    });
}

/** The stored draft; ITEM-RECEIVE opens the screen with "?product={id}", which becomes the first line. */
function loadInitial(key: string): ReceiveDraft {
    const draft = parseDraft(safeStorage()?.getItem(key) ?? null);
    if (typeof window === 'undefined') return draft;
    const param = new URLSearchParams(window.location.search).get('product');
    const id = Number(param);
    if (param === null || !Number.isSafeInteger(id) || id < 1 || draft.uuid !== null) return draft;
    return { ...draft, lines: addOne(draft.lines, id, null, newUuid()) };
}

/** SCR-RECEIVE: scan or search to add lines, review them in the entry summary and save one TB document (C-04). */
export default function ReceiveCreate({ outlet, suppliers, qreg }: Props) {
    const { auth, flags } = usePage().props;
    const can = useCan();
    const costing = flags.costing;
    const userId = auth.user?.id ?? 0;
    const storageKey = draftKey(userId, outlet.id);

    const device = useMemo(() => loadDevice(), []);
    const online = useOnline();
    const scanRef = useRef<HTMLInputElement>(null);
    const formRef = useRef<HTMLDivElement>(null);
    const listId = useId();

    // Touch devices without a scanner keep the keyboard closed: only refocus where it will not raise it.
    const refocus = useCallback(() => {
        const touch = window.matchMedia('(pointer: coarse)').matches;
        if (device.scannerAttached || !touch) scanRef.current?.focus();
    }, [device.scannerAttached]);

    // ---- Catalog and the device draft (RC-04) -----------------------------------------------------------
    const { products: catalog, failed: catalogFailed, refresh: loadCatalog } = useCatalog();
    const index = useMemo(() => buildIndex(catalog ?? []), [catalog]);
    const receivable = useMemo(() => (catalog ?? []).filter((p) => p.trackStock), [catalog]);

    const [initial] = useState(() => loadInitial(storageKey));
    const [draft, setDraft] = useState<ReceiveDraft>(initial);
    const draftRef = useRef(draft);
    const [restored, setRestored] = useState(() => hasContent(parseDraft(safeStorage()?.getItem(storageKey) ?? null)));
    const apply = useCallback((next: ReceiveDraft) => {
        draftRef.current = next;
        setDraft(next);
    }, []);

    useEffect(() => {
        try {
            const storage = safeStorage();
            if (hasContent(draft) || draft.uuid !== null) storage?.setItem(storageKey, serializeDraft(draft));
            else storage?.removeItem(storageKey);
        } catch {
            // A full or blocked storage must not stop receiving; the draft just is not restored after a reload.
        }
    }, [draft, storageKey]);

    // ---- Screen state -------------------------------------------------------------------------------------
    const [message, setMessage] = useState<FieldMessage | null>(null);
    const [unknown, setUnknown] = useState<string | null>(null);
    const [registering, setRegistering] = useState<string | null>(null);
    const [banner, setBanner] = useState<{ tone: 'warning' | 'error' | 'info'; text: string } | null>(null);
    const [announce, setAnnounce] = useState('');
    const [checked, setChecked] = useState(false);
    const [serverErrors, setServerErrors] = useState<ServerErrors>({});
    const [result, setResult] = useState<{ number: string; products: number } | null>(null);
    const [lastAdded, setLastAdded] = useState<string | null>(null);
    const [scanIgnored, setScanIgnored] = useState(false);
    const ignoredTimer = useRef<number | undefined>(undefined);

    // ---- Commit session (CS-03…CS-05): other commits repeat the idempotent request (RC-01) -----------
    const makeSession = useCallback(
        (uuid: string | null) =>
            createSession(
                (next) =>
                    setDraft((d) => {
                        const merged = { ...d, uuid: next };
                        draftRef.current = merged;
                        return merged;
                    }),
                uuid,
            ),
        [],
    );
    const [commit, setCommit] = useState(() => makeSession(initial.uuid));
    const sessionState = useSyncExternalStore(commit.subscribe.bind(commit), () => commit.state);
    const busy = sessionState !== 'idle';

    useEffect(() => {
        refocus();
    }, [refocus]);

    // Restored lines the catalog no longer has (inactive, untracked) or whose pack is gone cannot be received.
    const pruned = useRef(false);
    useEffect(() => {
        if (!catalog || pruned.current) return;
        pruned.current = true;
        let dropped = false;
        const lines: ReceiveLine[] = [];
        for (const l of draftRef.current.lines) {
            const p = index.byId.get(l.productId);
            if (!p || !p.trackStock) {
                dropped = true;
                continue;
            }
            lines.push(l.packId !== null && !packOf(l, p) ? { ...l, packId: null, cost: null } : l);
        }
        if (dropped || lines.some((l, i) => l !== draftRef.current.lines[i])) {
            apply({ ...draftRef.current, lines });
            toast.warning(
                'Ada produk di draf yang sudah tidak aktif atau tidak dicatat stoknya. Produk itu dihapus dari draf.',
            );
        }
    }, [catalog, index, apply]);

    const rows = useMemo(
        () =>
            draft.lines
                .map((line) => ({ line, product: index.byId.get(line.productId) }))
                .filter((r): r is { line: ReceiveLine; product: CatalogProduct } => r.product !== undefined),
        [draft.lines, index],
    );

    const lineErrors = (line: ReceiveLine, product: CatalogProduct, i: number) => ({
        qty: (checked ? qtyError(line, product) : null) ?? serverErrors[`lines.${i}.entered_qty_milli`] ?? null,
        cost: (checked ? costError(line, costing) : null) ?? serverErrors[`lines.${i}.unit_cost`] ?? null,
        product: serverErrors[`lines.${i}.product_id`] ?? serverErrors[`lines.${i}.pack_id`] ?? null,
    });

    const distinctProducts = new Set(draft.lines.map((l) => l.productId)).size;
    const values = rows.map((r) => lineValue(r.line, r.product));
    const total =
        costing && rows.length > 0 && values.every((v) => v !== null)
            ? values.reduce<number>((s, v) => s + (v as number), 0)
            : null;

    // ---- Draft edits ------------------------------------------------------------------------------------------
    const edited = () => {
        setRestored(false);
        setServerErrors({});
        setBanner(null);
    };

    const setLine = (id: string, change: Partial<ReceiveLine>) => {
        apply({
            ...draftRef.current,
            lines: draftRef.current.lines.map((l) => (l.id === id ? { ...l, ...change } : l)),
        });
        setRestored(false);
        setServerErrors({});
        setBanner(null);
    };

    const addProduct = (product: CatalogProduct, packId: number | null): boolean => {
        if (busy) {
            setMessage({ text: 'Memeriksa penerimaan sebelumnya…', tone: 'warning' });
            return false;
        }
        if (!product.trackStock) {
            setMessage({ text: `Stok ${product.name} tidak dicatat.`, tone: 'error' });
            playSound('error');
            return false;
        }
        const current = draftRef.current;
        const exists = current.lines.some((l) => l.productId === product.id && l.packId === packId);
        if (!exists && current.lines.length >= MAX_LINES) {
            setMessage({ text: `Satu penerimaan paling banyak ${MAX_LINES} baris.`, tone: 'error' });
            playSound('error');
            return false;
        }
        const next = addOne(current.lines, product.id, packId, newUuid());
        apply({ ...current, lines: next });
        edited();
        setMessage(null);
        const line = next.find((l) => l.productId === product.id && l.packId === packId);
        setLastAdded(line?.id ?? null);
        setAnnounce(`${product.name}, jumlah ${line?.qty ?? '1'}`);
        playSound('success');
        refocus();
        return true;
    };

    const removeLine = (line: ReceiveLine, name: string) => {
        const lines = draftRef.current.lines;
        const at = lines.findIndex((l) => l.id === line.id);
        if (at === -1) return;
        apply({ ...draftRef.current, lines: lines.filter((l) => l.id !== line.id) });
        edited();
        toast('Dihapus', {
            description: name,
            duration: 6000,
            action: {
                label: 'Urungkan',
                onClick: () => {
                    const now = draftRef.current.lines;
                    if (now.some((l) => l.id === line.id)) return;
                    const next = [...now];
                    next.splice(Math.min(at, next.length), 0, line);
                    apply({ ...draftRef.current, lines: next });
                },
            },
        });
        refocus();
    };

    const discard = () => {
        const before = draftRef.current;
        if (!hasContent(before) || busy) return;
        if (commit.uuid !== null) setCommit(makeSession(null));
        apply(EMPTY_DRAFT);
        edited();
        setChecked(false);
        setLastAdded(null);
        toast('Draf dihapus', {
            duration: 6000,
            action: {
                label: 'Urungkan',
                onClick: () => {
                    if (!hasContent(draftRef.current)) apply({ ...before, uuid: null });
                },
            },
        });
        refocus();
    };

    const newReceipt = () => {
        setResult(null);
        setMessage(null);
        window.setTimeout(refocus, 0);
    };

    // ---- Scan routing (IS-05…IS-18) ---------------------------------------------------------------------------
    const unknownCode = (code: string) => {
        setUnknown(code);
        setMessage({ text: `Barcode ${code} belum terdaftar.`, tone: 'error' });
        playSound('error');
    };

    // RCV-REGISTER: SCR-QREG with an optional price (R6); the registered product is added like a scan of its barcode.
    const afterRegister = async (reply: QregReply) => {
        setRegistering(null);
        setUnknown(null);
        setMessage(null);
        const fresh = await loadCatalog();
        const hit = fresh && reply.barcode ? lookupCode(buildIndex(fresh), reply.barcode) : null;
        if (hit) addProduct(hit.product, hit.pack?.id ?? null);
        else {
            setMessage({
                text: `${reply.name} sudah terdaftar, tetapi belum bisa ditambahkan. Muat ulang halaman.`,
                tone: 'warning',
            });
            refocus();
        }
    };

    const handleCode = async (code: string) => {
        if (!catalog) {
            setMessage({ text: 'Katalog masih dimuat. Coba lagi sebentar.', tone: 'warning' });
            return;
        }
        let hit = lookupCode(index, code);
        if (!hit) {
            // A product added a moment ago may be missing from this copy of the catalog: refresh once (IS-11).
            const fresh = await loadCatalog();
            hit = fresh ? lookupCode(buildIndex(fresh), code) : null;
        }
        if (hit) addProduct(hit.product, hit.pack?.id ?? null);
        else unknownCode(code);
    };

    const flashIgnored = () => {
        setScanIgnored(true);
        window.clearTimeout(ignoredTimer.current);
        ignoredTimer.current = window.setTimeout(() => setScanIgnored(false), IGNORED_MS);
    };

    useScanner({
        enabled: !busy && result === null,
        gapMs: device.burstGapMs,
        onIgnored: flashIgnored,
        onScan: (event: ScanEvent) => {
            const norm = normalizeCode(event.raw);
            if (!norm.ok) {
                if (norm.error) {
                    setMessage({ text: norm.error, tone: 'error' });
                    playSound('error');
                }
                return;
            }
            if (isDialogOpen()) {
                flashIgnored();
                return;
            }
            void handleCode(norm.code);
        },
    });

    const typedExact = (text: string): boolean => {
        const norm = normalizeCode(text);
        if (!norm.ok || !catalog) return false;
        const hit = lookupCode(index, norm.code);
        if (!hit) return false;
        addProduct(hit.product, hit.pack?.id ?? null);
        return true;
    };

    // ---- Save (CS-01…CS-06, RC-01, RC-02) ----------------------------------------------------------------------
    const buildBody = (): StoreBody => {
        const d = draftRef.current;
        const supplier = d.supplier.trim();
        const reference = d.reference.trim();
        return {
            ...(supplier !== '' ? { supplier_name: supplier } : {}),
            ...(reference !== '' ? { reference_no: reference } : {}),
            lines: toRequestLines(d.lines, index.byId),
        };
    };

    const showResult = (reply: StoreReply) => {
        setResult({ number: reply.number, products: reply.products });
        apply(EMPTY_DRAFT);
        setRestored(false);
        setChecked(false);
        setServerErrors({});
        setBanner(null);
        setMessage(null);
        playSound('success');
        void loadCatalog();
    };

    const handleOutcome = (out: CommitOutcome<StoreReply>) => {
        switch (out.kind) {
            case 'success':
                showResult(out.result);
                return;
            case 'not-recorded':
                setBanner({ tone: 'warning', text: 'Belum tercatat. Coba lagi.' });
                return;
            case 'unknown':
                setBanner({
                    tone: 'warning',
                    text: 'Koneksi terputus. Belum diketahui apakah penerimaan sudah tercatat. Pilih Periksa lagi.',
                });
                playSound('warning');
                return;
            case 'rejected':
                break;
            default:
                return;
        }

        const e = out.error as HttpError;
        playSound('error');
        if (e.status === 422) {
            const fields = (e.body?.fields ?? {}) as Record<string, string[] | string>;
            const flat: ServerErrors = {};
            for (const [key, value] of Object.entries(fields)) flat[key] = Array.isArray(value) ? value[0] : value;
            setServerErrors(flat);
            const nonLine = Object.entries(flat).filter(([k]) => !/^lines\.\d+\./.test(k));
            setBanner({
                tone: 'error',
                text: nonLine.length > 0 ? nonLine.map(([, v]) => v).join(' ') : 'Periksa kembali baris yang ditandai.',
            });
            focusFirstError(formRef.current);
            return;
        }
        if (e.code === 'IDEMPOTENCY_CONFLICT') {
            setBanner({
                tone: 'error',
                text: 'Draf berubah setelah percobaan sebelumnya. Simpan penerimaan sekali lagi.',
            });
            return;
        }
        if (e.status === 401 || e.status === 419) {
            setBanner({
                tone: 'error',
                text: 'Sesi berakhir. Muat ulang halaman dan masuk lagi. Draf Anda tetap tersimpan.',
            });
            return;
        }
        setBanner({ tone: 'error', text: e.message });
    };

    const submit = async () => {
        if (busy) {
            if (sessionState === 'locked') handleOutcome(await commit.check());
            return;
        }
        if (draft.lines.length === 0 || !online || rows.length !== draft.lines.length) return;
        setChecked(true);
        setBanner(null);
        const invalid = rows.some(
            ({ line, product }) => qtyError(line, product) !== null || costError(line, costing) !== null,
        );
        if (invalid) {
            setBanner({ tone: 'error', text: 'Periksa kembali baris yang ditandai.' });
            playSound('error');
            focusFirstError(formRef.current);
            return;
        }
        const body = buildBody();
        commit.remember(body);
        handleOutcome(await commit.submit(body));
    };

    // The product param is consumed by loadInitial; drop it so a reload does not add the line again.
    useEffect(() => {
        const url = new URL(window.location.href);
        if (!url.searchParams.has('product')) return;
        url.searchParams.delete('product');
        window.history.replaceState(window.history.state, '', url.pathname + url.search);
    }, []);

    // A kept uuid means an earlier attempt had no known outcome: ask the server before anything can be edited (RC-04).
    const rechecked = useRef(false);
    useEffect(() => {
        if (!catalog || rechecked.current || initial.uuid === null) return;
        rechecked.current = true;
        const lines = draftRef.current.lines;
        if (
            lines.length === 0 ||
            lines.some(
                (l) => !index.byId.has(l.productId) || qtyError(l, index.byId.get(l.productId) as CatalogProduct),
            )
        ) {
            apply({ ...draftRef.current, uuid: null });
            setCommit(makeSession(null));
            return;
        }
        commit.remember(buildBody());
        void commit.check().then(handleOutcome);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [catalog]);

    // The page title chip and scroll of a newly added line.
    useEffect(() => {
        if (lastAdded === null) return;
        document.getElementById(`line-${lastAdded}`)?.scrollIntoView({ block: 'nearest' });
    }, [lastAdded]);

    const empty = draft.lines.length === 0;
    const blocked = empty ? 'Belum ada produk.' : !online ? 'Menunggu koneksi' : null;
    const buttonLabel =
        sessionState === 'sending'
            ? 'Menyimpan…'
            : sessionState === 'checking'
              ? 'Memeriksa…'
              : sessionState === 'locked'
                ? 'Periksa lagi'
                : 'Simpan penerimaan';

    // ---- Result -----------------------------------------------------------------------------------------------------
    if (result) {
        return (
            <PageBody width="task">
                <Head title="Terima barang" />
                <PageHeader title="Terima barang" context={outlet.name} />
                <section
                    aria-labelledby="receive-done"
                    data-result
                    className="grid justify-items-center gap-3 px-4 py-8 text-center md:px-6"
                >
                    <CircleCheck className="size-10 text-success" aria-hidden />
                    <div>
                        <h2 id="receive-done" className="text-title-section">
                            Penerimaan tersimpan
                        </h2>
                        <p role="status" className="mt-1 text-sm text-muted-foreground">
                            <span className="tabular font-medium text-foreground" data-testid="receive-number">
                                {result.number}
                            </span>{' '}
                            tersimpan. Stok bertambah untuk {result.products} produk.
                        </p>
                    </div>
                    <div className="mt-1 grid w-full max-w-xs gap-2">
                        {can('stock.view') && (
                            <Button asChild variant="outline" size="lg">
                                <Link href={documentShow.url({ number: result.number })} data-action="RCV-VIEW-DOC">
                                    Lihat dokumen
                                </Link>
                            </Button>
                        )}
                        <Button type="button" size="lg" data-action="RCV-AGAIN" onClick={newReceipt}>
                            Terima barang lagi
                        </Button>
                    </div>
                </section>
            </PageBody>
        );
    }

    return (
        <div className="flex min-h-[calc(100dvh-3.5rem)] flex-col md:min-h-[calc(100dvh-1.25rem)]">
            <Head title="Terima barang" />
            <PageBody width="reading" className="w-full flex-1">
                <PageHeader
                    title="Terima barang"
                    context={
                        <>
                            {outlet.name}
                            {!empty && (
                                <span data-testid="draft-status">
                                    {' '}
                                    · {restored ? 'Draf dipulihkan' : 'Draf tersimpan'}
                                </span>
                            )}
                        </>
                    }
                    actions={
                        hasContent(draft) && (
                            <Button
                                type="button"
                                variant="outline"
                                data-action="RCV-DISCARD"
                                disabled={busy}
                                onClick={discard}
                            >
                                Hapus draf
                            </Button>
                        )
                    }
                />

                <div ref={formRef} className="grid gap-4">
                    {banner && (
                        <Banner tone={banner.tone}>
                            <span>{banner.text}</span>
                        </Banner>
                    )}
                    {sessionState === 'checking' && (
                        <Banner tone="info">
                            <span>Koneksi terputus. Memeriksa apakah sudah tercatat…</span>
                        </Banner>
                    )}

                    <fieldset disabled={busy} data-action="RCV-SUBMIT" className="contents">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label="Pemasok (opsional)" error={serverErrors.supplier_name}>
                                <Input
                                    name="supplier"
                                    list={listId}
                                    value={draft.supplier}
                                    maxLength={80}
                                    autoComplete="off"
                                    onChange={(e) => {
                                        apply({ ...draftRef.current, supplier: e.target.value });
                                        edited();
                                    }}
                                />
                            </Field>
                            <Field label="No. surat jalan (opsional)" error={serverErrors.reference_no}>
                                <Input
                                    name="reference"
                                    value={draft.reference}
                                    maxLength={40}
                                    autoComplete="off"
                                    onChange={(e) => {
                                        apply({ ...draftRef.current, reference: e.target.value });
                                        edited();
                                    }}
                                />
                            </Field>
                            <datalist id={listId}>
                                {suppliers.map((s) => (
                                    <option key={s} value={s} />
                                ))}
                            </datalist>
                        </div>

                        <ProductScanField
                            inputRef={scanRef}
                            products={receivable}
                            disabled={busy || catalog === null}
                            scannerAttached={device.scannerAttached}
                            hint={empty ? 'Scan barang pertama.' : null}
                            message={
                                scanIgnored
                                    ? {
                                          text: 'Scan diabaikan di kolom ini. Pindah ke kolom scan dulu.',
                                          tone: 'warning',
                                      }
                                    : message
                            }
                            onExact={typedExact}
                            onMiss={unknownCode}
                            onPick={(p) => addProduct(p, null)}
                            onTyping={() => setMessage(null)}
                            action="RCV-SCAN"
                        />

                        {qreg && unknown !== null && message?.text === `Barcode ${unknown} belum terdaftar.` && (
                            <div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    data-action="RCV-REGISTER"
                                    aria-label={`Daftarkan ${unknown}`}
                                    disabled={!online}
                                    onClick={() => setRegistering(unknown)}
                                >
                                    Daftarkan
                                </Button>
                            </div>
                        )}

                        <div aria-live="polite" className="sr-only">
                            {announce}
                        </div>

                        {catalog === null ? (
                            catalogFailed ? (
                                <ListFailed
                                    action="RCV-SCAN"
                                    message="Katalog gagal dimuat."
                                    onRetry={() => void loadCatalog()}
                                />
                            ) : (
                                <ListLoading rows={3} />
                            )
                        ) : (
                            rows.length > 0 && (
                                <ul className="grid gap-3" aria-label="Produk yang diterima">
                                    {rows.map(({ line, product }, i) => (
                                        <LineCard
                                            key={line.id}
                                            line={line}
                                            product={product}
                                            costing={costing}
                                            errors={lineErrors(line, product, i)}
                                            onChange={(change) => setLine(line.id, change)}
                                            onRemove={() => removeLine(line, product.name)}
                                        />
                                    ))}
                                </ul>
                            )
                        )}
                    </fieldset>
                </div>
            </PageBody>

            <ActionBar>
                <div className="min-w-0 flex-1">
                    <p className="tabular text-sm leading-tight font-medium" data-testid="receive-summary">
                        {empty ? '0 produk' : `${distinctProducts} produk`}
                        {total !== null && ` · ${formatMoney(total)}`}
                    </p>
                    {blocked && <p className="text-caption text-muted-foreground">{blocked}</p>}
                </div>
                <Button
                    type="button"
                    size="lg"
                    data-action="RCV-SUBMIT"
                    disabled={blocked !== null || sessionState === 'sending' || sessionState === 'checking'}
                    onClick={() => void submit()}
                >
                    {(sessionState === 'sending' || sessionState === 'checking') && <Spinner />}
                    {buttonLabel}
                </Button>
            </ActionBar>

            {qreg && registering !== null && (
                <QregDialog
                    context="receive"
                    code={registering}
                    products={catalog ?? []}
                    units={qreg.units}
                    categories={qreg.categories}
                    onDone={(reply) => void afterRegister(reply)}
                    onBack={() => {
                        setRegistering(null);
                        window.setTimeout(refocus, 0);
                    }}
                />
            )}
        </div>
    );
}

type LineErrors = { qty: string | null; cost: string | null; product: string | null };

/** One receiving line: quantity with its unit, the conversion, the cost per entered unit and the line value (W-10). */
function LineCard({
    line,
    product,
    costing,
    errors,
    onChange,
    onRemove,
}: {
    line: ReceiveLine;
    product: CatalogProduct;
    costing: boolean;
    errors: LineErrors;
    onChange: (change: Partial<ReceiveLine>) => void;
    onRemove: () => void;
}) {
    const unit = unitName(line, product);
    const pack = packOf(line, product);
    const decimal = allowsDecimalQty(line, product);
    const base = baseMilli(line, product);
    const value = lineValue(line, product);

    return (
        <li id={`line-${line.id}`} data-testid="receive-line" className="rounded-[10px] border bg-card p-3 md:p-4">
            <div className="flex items-start gap-3">
                <ProductThumb src={product.photo} size={40} />
                <div className="min-w-0 flex-1">
                    <p className="truncate text-sm font-medium">{product.name}</p>
                    <p className="text-caption truncate text-muted-foreground">
                        {product.code} · Stok {formatQtyUnit(product.stockMilli, product.unit)}
                    </p>
                </div>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    data-action="RCV-LINE-REMOVE"
                    aria-label={`Hapus ${product.name}`}
                    onClick={onRemove}
                >
                    <X aria-hidden />
                </Button>
            </div>
            {errors.product && (
                <p role="alert" className="mt-2 text-sm text-destructive">
                    {errors.product}
                </p>
            )}

            <div className="mt-3 grid gap-3 sm:grid-cols-[minmax(0,9rem)_minmax(0,1fr)_minmax(0,11rem)] sm:items-start">
                <Field
                    label={
                        <>
                            Jumlah<span className="sr-only"> {product.name}</span>
                        </>
                    }
                    error={errors.qty ?? undefined}
                    helper={pack && base !== null ? `= ${formatQtyUnit(base, product.unit)}` : undefined}
                >
                    <Input
                        inputMode={decimal ? 'decimal' : 'numeric'}
                        autoComplete="off"
                        value={line.qty}
                        maxLength={12}
                        className="tabular"
                        onChange={(e) => onChange({ qty: e.target.value.replace(/[^\d.,]/g, '') })}
                    />
                </Field>

                <div className="grid gap-1.5">
                    <span className="text-sm font-medium">
                        Satuan<span className="sr-only"> {product.name}</span>
                    </span>
                    {product.packs.length > 0 ? (
                        <select
                            aria-label={`Satuan ${product.name}`}
                            data-action="RCV-UNIT"
                            className={selectClass}
                            value={line.packId ?? ''}
                            onChange={(e) => {
                                const next = e.target.value === '' ? null : Number(e.target.value);
                                // The cost is per entered unit, so a different unit asks for its own cost.
                                onChange({ packId: next, cost: null });
                            }}
                        >
                            <option value="">{product.unit}</option>
                            {product.packs.map((k) => (
                                <option key={k.id} value={k.id}>
                                    {k.name} ({formatQtyUnit(k.factorMilli, product.unit)})
                                </option>
                            ))}
                        </select>
                    ) : (
                        <p className="flex h-9 items-center text-sm pointer-coarse:h-11">{product.unit}</p>
                    )}
                </div>

                {costing && (
                    <Field
                        label={
                            <>
                                Harga beli per {unit}
                                <span className="sr-only"> {product.name}</span>
                            </>
                        }
                        error={errors.cost ?? undefined}
                    >
                        <MoneyInput amount={line.cost} onAmount={(cost) => onChange({ cost })} />
                    </Field>
                )}
            </div>

            {costing && value !== null && (
                <p className="tabular mt-2 text-right text-sm font-medium" data-testid="line-value">
                    {formatMoney(value)}
                </p>
            )}
        </li>
    );
}

ReceiveCreate.layout = { title: 'Terima barang', task: true };
