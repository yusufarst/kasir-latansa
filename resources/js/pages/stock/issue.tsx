import { Head, Link, router, usePage } from '@inertiajs/react';
import { CircleCheck, X } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { toast } from 'sonner';

import { ActionBar } from '@/components/app/action-bar';
import { Field, focusFirstError } from '@/components/app/field';
import { ListFailed, ListLoading } from '@/components/app/list-state';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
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
import { formatQtyUnit } from '@/lib/format';
import { HttpError, requestJson } from '@/lib/http';
import {
    EMPTY_ISSUE,
    ISSUE_REASONS,
    type IssueDraft,
    issueDraftKey,
    issueHasContent,
    NOTE_MAX,
    noteError,
    parseIssue,
    RECEIPT_MAX,
    receiptError,
    receiptNumber,
    reasonLabel,
    serializeIssue,
    SUPPLIER_RETURN,
    shortages,
    toRequestLines,
} from '@/lib/issuing';
import { useCan } from '@/lib/permissions';
import {
    addOne,
    allowsDecimalQty,
    baseMilli,
    MAX_LINES,
    packOf,
    qtyError,
    type ReceiveLine,
    unitName,
} from '@/lib/receiving';
import { normalizeCode } from '@/lib/scanner';
import { isDialogOpen } from '@/lib/shell';
import { playSound } from '@/lib/sound';
import { newUuid } from '@/lib/uuid';
import { show as documentShow } from '@/routes/stock/documents';
import { store } from '@/routes/stock/issue';

type Props = {
    outlet: { id: number; name: string; allowNegativeStock: boolean };
    /** ITEM-ISSUE: the stock card opens this page with its product as the first line. */
    product: { id: number } | null;
    /** DOC-SUPPLIER-RETURN: a posted receipt of the outlet the issue returns goods of (KASIR-GAP-002). */
    receipt: string | null;
};

type StoreBody = {
    reason: string;
    note?: string;
    receipt_number?: string;
    lines: ReturnType<typeof toRequestLines>;
};
type StoreReply = { document_id: number; number: string; products: number; replayed: boolean };

const IGNORED_MS = 4000;

type ServerErrors = Record<string, string>;

/** The commit session of C-05; the store route has no status route, so an unknown outcome repeats the request (RC-01). */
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

/**
 * The stored draft; ITEM-ISSUE opens the screen with its product, which becomes the first line, and
 * DOC-SUPPLIER-RETURN with its receipt, which sets the reason and the receipt number.
 */
function loadInitial(key: string, first: number | null, receipt: string | null): IssueDraft {
    const draft = parseIssue(safeStorage()?.getItem(key) ?? null);
    if (draft.uuid !== null) return draft;
    const withReceipt = receipt === null ? draft : { ...draft, reason: SUPPLIER_RETURN, receipt };
    return first === null ? withReceipt : { ...withReceipt, lines: addOne(withReceipt.lines, first, null, newUuid()) };
}

/** SCR-ISSUE: a reason, scanned lines and one BK document (C-05); the quantity a line asks for is checked by the server. */
export default function IssueCreate({ outlet, product: first, receipt: presetReceipt }: Props) {
    const { auth } = usePage().props;
    const can = useCan();
    const userId = auth.user?.id ?? 0;
    const storageKey = issueDraftKey(userId, outlet.id);

    const device = useMemo(() => loadDevice(), []);
    const online = useOnline();
    const scanRef = useRef<HTMLInputElement>(null);
    const formRef = useRef<HTMLDivElement>(null);

    // Touch devices without a scanner keep the keyboard closed: only refocus where it will not raise it.
    const refocus = useCallback(() => {
        const touch = window.matchMedia('(pointer: coarse)').matches;
        if (device.scannerAttached || !touch) scanRef.current?.focus();
    }, [device.scannerAttached]);

    // ---- Catalog and the device draft (RC-04) -----------------------------------------------------------
    const { products: catalog, failed: catalogFailed, refresh: loadCatalog } = useCatalog();
    const index = useMemo(() => buildIndex(catalog ?? []), [catalog]);
    const issuable = useMemo(() => (catalog ?? []).filter((p) => p.trackStock), [catalog]);

    const [initial] = useState(() => loadInitial(storageKey, first?.id ?? null, presetReceipt));
    const [draft, setDraft] = useState<IssueDraft>(initial);
    const draftRef = useRef(draft);
    const [restored, setRestored] = useState(() =>
        issueHasContent(parseIssue(safeStorage()?.getItem(storageKey) ?? null)),
    );
    const apply = useCallback((next: IssueDraft) => {
        draftRef.current = next;
        setDraft(next);
    }, []);

    useEffect(() => {
        try {
            const storage = safeStorage();
            if (issueHasContent(draft) || draft.uuid !== null) storage?.setItem(storageKey, serializeIssue(draft));
            else storage?.removeItem(storageKey);
        } catch {
            // A full or blocked storage must not stop issuing; the draft just is not restored after a reload.
        }
    }, [draft, storageKey]);

    // ---- Screen state -------------------------------------------------------------------------------------
    const [message, setMessage] = useState<FieldMessage | null>(null);
    const [banner, setBanner] = useState<{ tone: 'warning' | 'error' | 'info'; text: string } | null>(null);
    const [announce, setAnnounce] = useState('');
    const [checked, setChecked] = useState(false);
    const [serverErrors, setServerErrors] = useState<ServerErrors>({});
    /** BR-14 answers of the server: product id → available thousandths. */
    const [serverShort, setServerShort] = useState<Map<number, number>>(new Map());
    const [result, setResult] = useState<{ number: string; products: number } | null>(null);
    const [lastAdded, setLastAdded] = useState<string | null>(null);
    const [scanIgnored, setScanIgnored] = useState(false);
    const ignoredTimer = useRef<number | undefined>(undefined);

    // ---- Commit session (CS-03…CS-05) ------------------------------------------------------------------------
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

    // A page opened again from the menu after a result starts a new entry.
    useEffect(() => router.on('navigate', () => setResult(null)), []);

    // Restored lines the catalog no longer has (inactive, untracked) or whose pack is gone cannot be issued.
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
            lines.push(l.packId !== null && !packOf(l, p) ? { ...l, packId: null } : l);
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

    // BR-14 preview from the catalog's balances; the locked balance at saving time decides (CS-06).
    const preview = useMemo(
        () => (outlet.allowNegativeStock ? new Map<number, number>() : shortages(draft.lines, index.byId)),
        [outlet.allowNegativeStock, draft.lines, index],
    );

    const lineErrors = (line: ReceiveLine, product: CatalogProduct, i: number) => {
        const serverAvailable = serverShort.get(product.id);
        const available = serverAvailable ?? preview.get(product.id);
        return {
            qty: (checked ? qtyError(line, product) : null) ?? serverErrors[`lines.${i}.entered_qty_milli`] ?? null,
            product: serverErrors[`lines.${i}.product_id`] ?? serverErrors[`lines.${i}.pack_id`] ?? null,
            short:
                available === undefined
                    ? null
                    : {
                          text: `Stok ${product.name} tidak cukup. Tersedia ${formatQtyUnit(available, product.unit)}.`,
                          confirmed: serverAvailable !== undefined,
                      },
        };
    };

    const distinctProducts = new Set(draft.lines.map((l) => l.productId)).size;
    const reason = reasonLabel(draft.reason);
    const reasonError = serverErrors.reason;
    const noteProblem = (checked ? noteError(draft) : null) ?? serverErrors.note ?? null;
    const receiptProblem = (checked ? receiptError(draft) : null) ?? serverErrors.receipt_number ?? null;

    // ---- Draft edits ------------------------------------------------------------------------------------------
    const edited = () => {
        setRestored(false);
        setServerErrors({});
        setServerShort(new Map());
        setBanner(null);
    };

    const setLine = (id: string, change: Partial<ReceiveLine>) => {
        apply({
            ...draftRef.current,
            lines: draftRef.current.lines.map((l) => (l.id === id ? { ...l, ...change } : l)),
        });
        edited();
    };

    const addProduct = (product: CatalogProduct, packId: number | null): boolean => {
        if (busy) {
            setMessage({ text: 'Memeriksa pengeluaran sebelumnya…', tone: 'warning' });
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
            setMessage({ text: `Satu pengeluaran paling banyak ${MAX_LINES} baris.`, tone: 'error' });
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
        if (!issueHasContent(before) || busy) return;
        if (commit.uuid !== null) setCommit(makeSession(null));
        apply(EMPTY_ISSUE);
        edited();
        setChecked(false);
        setLastAdded(null);
        toast('Draf dihapus', {
            duration: 6000,
            action: {
                label: 'Urungkan',
                onClick: () => {
                    if (!issueHasContent(draftRef.current)) apply({ ...before, uuid: null });
                },
            },
        });
        refocus();
    };

    // ---- Scan routing (IS-05…IS-18): no registration when issuing, an unknown code is only an error ----------
    const unknownCode = (code: string) => {
        setMessage({ text: `Barcode ${code} belum terdaftar.`, tone: 'error' });
        playSound('error');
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
        const note = d.note.trim();
        const receipt = receiptNumber(d);
        return {
            reason: d.reason,
            ...(note !== '' ? { note } : {}),
            ...(receipt !== null ? { receipt_number: receipt } : {}),
            lines: toRequestLines(d.lines, index.byId),
        };
    };

    const showResult = (reply: StoreReply) => {
        setResult({ number: reply.number, products: reply.products });
        apply(EMPTY_ISSUE);
        setRestored(false);
        setChecked(false);
        setServerErrors({});
        setServerShort(new Map());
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
                    text: 'Koneksi terputus. Belum diketahui apakah pengeluaran sudah tercatat. Pilih Periksa lagi.',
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
            const nonLine = Object.entries(flat).filter(
                ([k]) => !/^lines\.\d+\./.test(k) && k !== 'note' && k !== 'reason' && k !== 'receipt_number',
            );
            setBanner({
                tone: 'error',
                text: nonLine.length > 0 ? nonLine.map(([, v]) => v).join(' ') : 'Periksa kembali baris yang ditandai.',
            });
            focusFirstError(formRef.current);
            return;
        }
        if (e.code === 'INSUFFICIENT_STOCK') {
            // BR-14: every short line is listed with what is available (docs/04 §9.2 CS-06).
            const list = (e.body?.details?.lines ?? []) as { product_id: number; available_milli: number }[];
            setServerShort(new Map(list.map((l) => [l.product_id, l.available_milli])));
            setBanner({ tone: 'error', text: e.message });
            void loadCatalog();
            return;
        }
        if (e.code === 'IDEMPOTENCY_CONFLICT') {
            setBanner({
                tone: 'error',
                text: 'Draf berubah setelah percobaan sebelumnya. Simpan pengeluaran sekali lagi.',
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
        const d = draftRef.current;
        if (d.lines.length === 0 || d.reason === '' || !online || rows.length !== d.lines.length) return;
        setChecked(true);
        setBanner(null);
        const invalid =
            noteError(d) !== null ||
            receiptError(d) !== null ||
            rows.some(({ line, product }) => qtyError(line, product) !== null);
        if (invalid) {
            setBanner({
                tone: 'error',
                text: noteError(d) ?? receiptError(d) ?? 'Periksa kembali baris yang ditandai.',
            });
            playSound('error');
            focusFirstError(formRef.current);
            return;
        }
        const body = buildBody();
        commit.remember(body);
        handleOutcome(await commit.submit(body));
    };

    // The product of ITEM-ISSUE and the receipt of DOC-SUPPLIER-RETURN are consumed by loadInitial; drop them so a
    // reload does not apply them again.
    useEffect(() => {
        const url = new URL(window.location.href);
        if (!url.searchParams.has('product') && !url.searchParams.has('receipt')) return;
        url.searchParams.delete('product');
        url.searchParams.delete('receipt');
        window.history.replaceState(window.history.state, '', url.pathname + url.search);
    }, []);

    // A kept uuid means an earlier attempt had no known outcome: ask the server before anything can be edited (RC-04).
    const rechecked = useRef(false);
    useEffect(() => {
        if (!catalog || rechecked.current || initial.uuid === null) return;
        rechecked.current = true;
        const d = draftRef.current;
        if (
            d.lines.length === 0 ||
            d.reason === '' ||
            d.lines.some(
                (l) => !index.byId.has(l.productId) || qtyError(l, index.byId.get(l.productId) as CatalogProduct),
            )
        ) {
            apply({ ...d, uuid: null });
            setCommit(makeSession(null));
            return;
        }
        commit.remember(buildBody());
        void commit.check().then(handleOutcome);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [catalog]);

    // Scroll of a newly added line.
    useEffect(() => {
        if (lastAdded === null) return;
        document.getElementById(`line-${lastAdded}`)?.scrollIntoView({ block: 'nearest' });
    }, [lastAdded]);

    const empty = draft.lines.length === 0;
    const blocked = empty
        ? 'Belum ada produk.'
        : draft.reason === ''
          ? 'Pilih alasan pengeluaran.'
          : !online
            ? 'Menunggu koneksi'
            : null;
    const buttonLabel =
        sessionState === 'sending'
            ? 'Menyimpan…'
            : sessionState === 'checking'
              ? 'Memeriksa…'
              : sessionState === 'locked'
                ? 'Periksa lagi'
                : 'Simpan pengeluaran';

    // ---- Result -----------------------------------------------------------------------------------------------------
    if (result) {
        return (
            <PageBody width="task">
                <Head title="Keluarkan barang" />
                <PageHeader title="Keluarkan barang" context={outlet.name} />
                <section
                    aria-labelledby="issue-done"
                    data-result
                    className="grid justify-items-center gap-3 px-4 py-8 text-center md:px-6"
                >
                    <CircleCheck className="size-10 text-success" aria-hidden />
                    <div>
                        <h2 id="issue-done" className="text-title-section">
                            Pengeluaran tersimpan
                        </h2>
                        <p role="status" className="mt-1 text-sm text-muted-foreground">
                            <span className="tabular font-medium text-foreground" data-testid="issue-number">
                                {result.number}
                            </span>{' '}
                            tersimpan. Stok berkurang untuk {result.products} produk.
                        </p>
                    </div>
                    {can('stock.view') && (
                        <div className="mt-1 grid w-full max-w-xs gap-2">
                            <Button asChild variant="outline" size="lg">
                                <Link href={documentShow.url({ number: result.number })} data-action="ISS-VIEW-DOC">
                                    Lihat dokumen
                                </Link>
                            </Button>
                        </div>
                    )}
                </section>
            </PageBody>
        );
    }

    return (
        <div className="flex min-h-[calc(100dvh-3.5rem)] flex-col md:min-h-[calc(100dvh-1.25rem)]">
            <Head title="Keluarkan barang" />
            <PageBody width="reading" className="w-full flex-1">
                <PageHeader
                    title="Keluarkan barang"
                    context={
                        <>
                            {outlet.name}
                            {issueHasContent(draft) && (
                                <span data-testid="draft-status">
                                    {' '}
                                    · {restored ? 'Draf dipulihkan' : 'Draf tersimpan'}
                                </span>
                            )}
                        </>
                    }
                    actions={
                        issueHasContent(draft) && (
                            <Button
                                type="button"
                                variant="outline"
                                data-action="ISS-DISCARD"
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

                    <fieldset disabled={busy} data-action="ISS-SUBMIT" className="contents">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field label="Alasan pengeluaran" error={reasonError}>
                                <select
                                    name="reason"
                                    className={selectClass}
                                    value={draft.reason}
                                    onChange={(e) => {
                                        apply({ ...draftRef.current, reason: e.target.value });
                                        edited();
                                    }}
                                >
                                    <option value="">Pilih alasan</option>
                                    {ISSUE_REASONS.map((r) => (
                                        <option key={r.key} value={r.key}>
                                            {r.label}
                                        </option>
                                    ))}
                                </select>
                            </Field>
                            <Field
                                label={draft.reason === 'lainnya' ? 'Catatan' : 'Catatan (opsional)'}
                                error={noteProblem ?? undefined}
                            >
                                <Input
                                    name="note"
                                    value={draft.note}
                                    maxLength={NOTE_MAX}
                                    autoComplete="off"
                                    onChange={(e) => {
                                        apply({ ...draftRef.current, note: e.target.value });
                                        edited();
                                    }}
                                />
                            </Field>
                            {draft.reason === SUPPLIER_RETURN && (
                                <Field
                                    label="No. penerimaan"
                                    error={receiptProblem ?? undefined}
                                    helper="Nilai barang mengikuti harga beli di penerimaan ini."
                                >
                                    <Input
                                        name="receipt_number"
                                        value={draft.receipt}
                                        maxLength={RECEIPT_MAX}
                                        autoComplete="off"
                                        placeholder="TB-…"
                                        onChange={(e) => {
                                            apply({ ...draftRef.current, receipt: e.target.value });
                                            edited();
                                        }}
                                    />
                                </Field>
                            )}
                        </div>

                        <ProductScanField
                            inputRef={scanRef}
                            products={issuable}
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
                            action="ISS-SCAN"
                        />

                        <div aria-live="polite" className="sr-only">
                            {announce}
                        </div>

                        {catalog === null ? (
                            catalogFailed ? (
                                <ListFailed
                                    action="ISS-SCAN"
                                    message="Katalog gagal dimuat."
                                    onRetry={() => void loadCatalog()}
                                />
                            ) : (
                                <ListLoading rows={3} />
                            )
                        ) : (
                            rows.length > 0 && (
                                <ul className="grid gap-3" aria-label="Produk yang dikeluarkan">
                                    {rows.map(({ line, product }, i) => (
                                        <LineCard
                                            key={line.id}
                                            line={line}
                                            product={product}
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
                    <p className="tabular text-sm leading-tight font-medium" data-testid="issue-summary">
                        {empty ? '0 produk' : `${distinctProducts} produk`}
                        {reason && ` · ${reason}`}
                    </p>
                    {blocked && <p className="text-caption text-muted-foreground">{blocked}</p>}
                </div>
                <Button
                    type="button"
                    size="lg"
                    data-action="ISS-SUBMIT"
                    disabled={blocked !== null || sessionState === 'sending' || sessionState === 'checking'}
                    onClick={() => void submit()}
                >
                    {(sessionState === 'sending' || sessionState === 'checking') && <Spinner />}
                    {buttonLabel}
                </Button>
            </ActionBar>
        </div>
    );
}

type LineErrors = {
    qty: string | null;
    product: string | null;
    short: { text: string; confirmed: boolean } | null;
};

/** One issue line: quantity with its unit, the conversion and what the stock can give. */
function LineCard({
    line,
    product,
    errors,
    onChange,
    onRemove,
}: {
    line: ReceiveLine;
    product: CatalogProduct;
    errors: LineErrors;
    onChange: (change: Partial<ReceiveLine>) => void;
    onRemove: () => void;
}) {
    const pack = packOf(line, product);
    const decimal = allowsDecimalQty(line, product);
    const base = baseMilli(line, product);
    const unit = unitName(line, product);

    return (
        <li id={`line-${line.id}`} data-testid="issue-line" className="rounded-[10px] border bg-card p-3 md:p-4">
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
                    data-action="ISS-LINE-REMOVE"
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

            <div className="mt-3 grid gap-3 sm:grid-cols-[minmax(0,9rem)_minmax(0,1fr)] sm:items-start">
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
                            data-action="ISS-UNIT"
                            className={selectClass}
                            value={line.packId ?? ''}
                            onChange={(e) =>
                                onChange({ packId: e.target.value === '' ? null : Number(e.target.value) })
                            }
                        >
                            <option value="">{product.unit}</option>
                            {product.packs.map((k) => (
                                <option key={k.id} value={k.id}>
                                    {k.name} ({formatQtyUnit(k.factorMilli, product.unit)})
                                </option>
                            ))}
                        </select>
                    ) : (
                        <p className="flex h-9 items-center text-sm pointer-coarse:h-11">{unit}</p>
                    )}
                </div>
            </div>

            {errors.short && (
                <p
                    role={errors.short.confirmed ? 'alert' : 'status'}
                    data-testid="issue-short"
                    className={errors.short.confirmed ? 'mt-2 text-sm text-destructive' : 'mt-2 text-sm text-warning'}
                >
                    {errors.short.text}
                </p>
            )}
        </li>
    );
}

IssueCreate.layout = { title: 'Keluarkan barang', task: true };
