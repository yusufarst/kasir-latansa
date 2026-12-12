import { Head, Link, usePage } from '@inertiajs/react';
import { CircleAlert, TriangleAlert } from 'lucide-react';
import { type ReactNode, useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { toast } from 'sonner';

import { Field } from '@/components/app/field';
import { PageBody } from '@/components/app/page-header';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { type Approver, ApprovalDialog, bindsSignature } from '@/components/approvals/approval-dialog';
import { CartPanel, CartSheet, PhoneBar, type SummaryProps } from '@/components/pos/cart-panel';
import type { DiscountView } from '@/components/pos/cart-summary';
import { DiscountDialog } from '@/components/pos/discount-dialog';
import { OpenShift } from '@/components/pos/open-shift';
import { type CheckoutPayment, PayDialog, type PaymentMethod } from '@/components/pos/pay-dialog';
import { type CorrectionReply, StockCorrectDialog } from '@/components/pos/stock-correct-dialog';
import { QregDialog } from '@/components/qreg/qreg-dialog';
import { type Category, CategoryChips, ProductGrid } from '@/components/pos/product-grid';
import { ResultPanel, type SaleResult } from '@/components/pos/result-panel';
import { TabGate } from '@/components/pos/tab-gate';
import { type FieldMessage, ScanField } from '@/components/pos/scan-field';
import { ShiftChip } from '@/components/shifts/shift-chip';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Skeleton } from '@/components/ui/skeleton';
import { useCatalog } from '@/hooks/use-catalog';
import { useIsPhone } from '@/hooks/use-media-query';
import { useOnline } from '@/hooks/use-online';
import { type ScanEvent, useScanner } from '@/hooks/use-scanner';
import {
    addQty,
    type CartLine,
    cartKey,
    cartTotal,
    itemCount,
    MAX_LINE_QTY_MILLI,
    parseDraft,
    removeLine,
    resolve,
    serializeDraft,
    setQty,
    stockShortage,
    toCheckoutLines,
} from '@/lib/cart';
import {
    buildIndex,
    type CatalogPack,
    type CatalogProduct,
    type Found,
    lookupCode,
    unsellableReason,
} from '@/lib/catalog';
import { CommitSession, type CommitOutcome, type StatusReply } from '@/lib/commit';
import {
    approvalBinds,
    approvalSummary,
    type CartDiscount,
    discountOf,
    discountProblem,
    netTotal,
    toCheckoutDiscount,
} from '@/lib/discount';
import { loadDevice, safeStorage, withPaperWidth } from '@/lib/device';
import { formatDateTime, formatQty, formatQtyUnit } from '@/lib/format';
import { getJson, HttpError, requestJson } from '@/lib/http';
import { applyMultiplier, MULTIPLIER_INVALID, readTypedMultiplier } from '@/lib/multiplier';
import { isPayKey } from '@/lib/pos-keys';
import { normalizeCode } from '@/lib/scanner';
import { isDialogOpen } from '@/lib/shell';
import { useCan } from '@/lib/permissions';
import { parseQty, qtyToInput } from '@/lib/qty';
import type { QregCategory, QregReply, QregUnit } from '@/lib/quick-register';
import { parseSaleNumber } from '@/lib/sale-number';
import { playSound } from '@/lib/sound';
import { printUrl } from '@/lib/print';
import { newUuid } from '@/lib/uuid';
import { cn } from '@/lib/utils';
import { lookup as catalogLookup } from '@/routes/catalog';
import { checkout } from '@/routes/pos';
import { isStale, sessionStore } from '@/lib/shift';
import { status as checkoutStatus } from '@/routes/pos/checkout';
import { index as salesIndex, receipt } from '@/routes/sales';
import { edit as closeEdit } from '@/routes/shifts/close';
import type { Highlight } from '@/components/pos/cart-lines';

type Shift = {
    id: number;
    status: 'OPEN' | 'COUNTED';
    openingFloat: number;
    openedAt: string;
    businessDate: string;
};

type Props = {
    outlet: { id: number; code: string; name: string; allowNegativeStock?: boolean };
    shift: Shift | null;
    suggestedFloat: number;
    paymentMethods: PaymentMethod[];
    categories: Category[];
    can: { reprint: boolean; discount: boolean; discountDirect: boolean };
    /** Who can approve a discount for a Kasir (SCR-APPROVAL); empty for holders of pos.discount. */
    approvers: Approver[];
    /** The unit and category lists of the quick registration dialog (SCR-QREG). */
    qreg: { units: QregUnit[]; categories: QregCategory[] };
};

type CheckoutBody = {
    lines: ReturnType<typeof toCheckoutLines>;
    payments: CheckoutPayment[];
} & ReturnType<typeof toCheckoutDiscount>;
type CheckoutReply = {
    sale_id: number;
    number: string;
    grand_total: number;
    cash_tendered: number | null;
    change_amount: number;
};

const IGNORED_MS = 4000;

function toResult(r: CheckoutReply): SaleResult {
    return {
        number: r.number,
        grandTotal: r.grand_total,
        cashTendered: r.cash_tendered,
        changeAmount: r.change_amount,
    };
}

function Banner({ tone, children }: { tone: 'warning' | 'error'; children: ReactNode }) {
    return (
        <Alert
            className={cn(
                tone === 'error'
                    ? 'border-destructive/40 bg-destructive-tint text-destructive'
                    : 'border-warning/40 bg-warning-tint text-warning',
            )}
        >
            {tone === 'error' ? <CircleAlert aria-hidden /> : <TriangleAlert aria-hidden />}
            <div className="col-start-2 grid gap-2 text-sm font-medium">{children}</div>
        </Alert>
    );
}

/** SCR-POS: the open-shift form, or the register once the cashier's shift is open. */
export default function PosIndex({
    outlet,
    shift,
    suggestedFloat,
    paymentMethods,
    categories,
    can,
    approvers,
    qreg,
}: Props) {
    const { auth } = usePage().props;

    if (shift === null) {
        return (
            <>
                <Head title="Kasir" />
                <div className="flex justify-end px-6 pt-6 max-md:hidden">
                    <ShiftChip />
                </div>
                <OpenShift suggestedFloat={suggestedFloat} />
            </>
        );
    }

    if (shift.status === 'COUNTED') {
        return (
            <PageBody width="task">
                <Head title="Kasir" />
                <div className="flex flex-wrap items-center justify-between gap-2 pb-4">
                    <h1 className="text-title-page">Kasir</h1>
                    <ShiftChip className="max-md:hidden" />
                </div>
                <Banner tone="warning">
                    <span>
                        Shift sedang ditutup. Buka menu Shift di bagian atas, lalu pilih Tutup shift untuk menyelesaikan
                        atau kembali berjualan.
                    </span>
                </Banner>
            </PageBody>
        );
    }

    return (
        <TabGate userId={auth.user?.id ?? 0} outletId={outlet.id}>
            <Register
                outlet={outlet}
                methods={paymentMethods}
                categories={categories}
                canReprint={can.reprint}
                canDiscount={can.discount}
                discountDirect={can.discountDirect}
                approvers={approvers}
                qreg={qreg}
                userId={auth.user?.id ?? 0}
            />
        </TabGate>
    );
}

type RegisterProps = {
    outlet: Props['outlet'];
    methods: PaymentMethod[];
    categories: Category[];
    canReprint: boolean;
    canDiscount: boolean;
    discountDirect: boolean;
    approvers: Approver[];
    qreg: Props['qreg'];
    userId: number;
};

function Register({
    outlet,
    methods,
    categories,
    canReprint,
    canDiscount,
    discountDirect,
    approvers,
    qreg: qregLists,
    userId,
}: RegisterProps) {
    const device = useMemo(() => loadDevice(), []);
    const online = useOnline();
    const allowed = useCan();
    const isPhone = useIsPhone();
    const storageKey = cartKey(userId, outlet.id);
    const scanRef = useRef<HTMLInputElement>(null);

    // Touch devices without a scanner keep the keyboard closed: only refocus where it will not raise it.
    const refocus = useCallback(() => {
        const touch = window.matchMedia('(pointer: coarse)').matches;
        if (device.scannerAttached || !touch) scanRef.current?.focus();
    }, [device.scannerAttached]);

    // ---- Catalog (docs/04 §9.9) ------------------------------------------------------------------
    const { products: catalog, failed: catalogFailed, refresh: loadCatalog, patch: patchCatalog } = useCatalog();
    const [blocksNegative, setBlocksNegative] = useState(outlet.allowNegativeStock !== true);
    const index = useMemo(() => buildIndex(catalog ?? []), [catalog]);

    // ---- Cart and its device draft (RC-04) -------------------------------------------------------
    const [initial] = useState(() => parseDraft(safeStorage()?.getItem(storageKey) ?? null));
    const [lines, setLines] = useState<CartLine[]>(initial.lines);
    const linesRef = useRef(lines);
    const [uuid, setUuid] = useState<string | null>(initial.uuid);
    // CAP-22: the cart discount, with a Kasir's approval token, belongs to the device draft like the lines (RC-04).
    const [discount, setDiscountState] = useState<CartDiscount | null>(canDiscount ? (initial.discount ?? null) : null);
    const discountRef = useRef(discount);
    const setDiscount = useCallback((next: CartDiscount | null) => {
        discountRef.current = next;
        setDiscountState(next);
    }, []);
    const apply = useCallback((next: CartLine[]) => {
        linesRef.current = next;
        setLines(next);
    }, []);

    useEffect(() => {
        try {
            safeStorage()?.setItem(storageKey, serializeDraft({ lines, uuid, ...(discount ? { discount } : {}) }));
        } catch {
            // A full or blocked storage must not stop selling; the cart just is not restored after a reload.
        }
    }, [lines, uuid, discount, storageKey]);

    // Restored lines the catalog no longer has cannot be sold: say so instead of dropping them silently.
    const pruned = useRef(false);
    useEffect(() => {
        if (!catalog || pruned.current) return;
        pruned.current = true;
        const known = linesRef.current.filter((l) => index.byId.has(l.productId));
        if (known.length !== linesRef.current.length) {
            apply(known);
            toast.warning(
                'Ada barang di keranjang yang sudah tidak ada di katalog. Barang itu dihapus dari keranjang.',
            );
        }
    }, [catalog, index, apply]);

    const rows = useMemo(() => resolve(lines, index.byId), [lines, index]);
    const subtotal = useMemo(() => cartTotal(lines, index.byId), [lines, index]);
    const total = useMemo(() => netTotal(subtotal, discount), [subtotal, discount]);
    const discountCut = useMemo(() => discountOf(subtotal, discount), [subtotal, discount]);
    // GAP-004: a Kasir's discount approval backs exactly the cart it was given for (lines, quantities and the prices
    // shown). Once the cart differs, its token is dropped and Bayar asks for a new approval (J-06).
    const checkoutLines = useMemo(() => toCheckoutLines(lines, index.byId), [lines, index]);
    const cartSignature = useMemo(() => bindsSignature({ lines: checkoutLines }), [checkoutLines]);
    useEffect(() => {
        const current = discountRef.current;
        if (catalog === null || current === null || current.token === null) return;
        if (current.bound !== cartSignature) setDiscount({ ...current, token: null, approver: null, bound: null });
    }, [catalog, cartSignature, setDiscount]);
    const discountIssue = useMemo(() => discountProblem(subtotal, discount), [subtotal, discount]);
    const count = useMemo(() => itemCount(rows.map((r) => r.line)), [rows]);
    const inCart = useMemo(() => new Map(lines.map((l) => [l.productId, l.qtyMilli])), [lines]);

    // ---- Commit session (CS-03…CS-05) --------------------------------------------------------------
    const [commit] = useState(
        () =>
            new CommitSession<CheckoutBody, CheckoutReply>(
                {
                    send: async (key, body, signal) => {
                        const { data } = await requestJson<CheckoutReply>(
                            'POST',
                            checkout.url(),
                            { client_uuid: key, ...body },
                            { signal },
                        );
                        return data;
                    },
                    status: async (key) => {
                        const { data } = await getJson<{ recorded: boolean } & Partial<CheckoutReply>>(
                            checkoutStatus.url(key),
                        );
                        return (
                            data.recorded ? { recorded: true, result: data as CheckoutReply } : { recorded: false }
                        ) as StatusReply<CheckoutReply>;
                    },
                    newUuid,
                    onUuid: setUuid,
                },
                initial.uuid,
            ),
    );
    const sessionState = useSyncExternalStore(commit.subscribe.bind(commit), () => commit.state);
    const locked = sessionState !== 'idle';

    // ---- Stale shift (POS-STALE-CLOSE, POS-STALE-CONTINUE): non-blocking, hidden for this session ----
    const ownShift = usePage().props.ownShift;
    const staleKey = `kasir:stale-dismissed:${ownShift?.id ?? 0}`;
    const [staleDismissed, setStaleDismissed] = useState(() => sessionStore()?.getItem(staleKey) === '1');
    const stale = ownShift !== null && ownShift.status === 'OPEN' && isStale(ownShift.openedAt) && !staleDismissed;

    // ---- Screen state --------------------------------------------------------------------------------
    const [message, setMessage] = useState<FieldMessage | null>(null);
    const [banner, setBanner] = useState<{ tone: 'warning' | 'error'; text: string } | null>(null);
    const [announce, setAnnounce] = useState('');
    const [category, setCategory] = useState<number | null>(null);
    const [highlight, setHighlight] = useState<Highlight>(null);
    const highlightN = useRef(0);
    const [changedPrices, setChangedPrices] = useState<Set<number>>(new Set());
    const [notSellable, setNotSellable] = useState<Map<number, string>>(new Map());
    const [unknown, setUnknown] = useState<string[]>([]);
    const [unknownOpen, setUnknownOpen] = useState(false);
    const [result, setResult] = useState<SaleResult | null>(null);
    const [printFailed, setPrintFailed] = useState(false);
    const [payOpen, setPayOpen] = useState(false);
    const [payKey, setPayKey] = useState(0);
    const [payNotice, setPayNotice] = useState<{ tone: 'info' | 'error'; text: string } | null>(null);
    const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
    const [sheetOpen, setSheetOpen] = useState(false);
    const [editing, setEditing] = useState<number | null>(null);
    const [scanIgnored, setScanIgnored] = useState(false);
    // POS-MULTIPLIER (IS-10): `n*` typed in the scan field sets the quantity of the next add, in thousandths.
    const [multiplier, setMultiplier] = useState<number | null>(null);
    const [discountOpen, setDiscountOpen] = useState(false);
    const [renewOpen, setRenewOpen] = useState(false);
    const [askers, setAskers] = useState<Approver[]>(approvers);
    // SCR-QREG: the code being registered (or the unpriced product to price) and the line being corrected (BR-16).
    const [registering, setRegistering] = useState<{ code: string; priceFor: CatalogProduct | null } | null>(null);
    const [pricePrompt, setPricePrompt] = useState<CatalogProduct | null>(null);
    const [correcting, setCorrecting] = useState<number | null>(null);
    const reopenSheet = useRef(false);
    const ignoredTimer = useRef<number | undefined>(undefined);

    useEffect(() => {
        refocus();
    }, [refocus]);

    // ---- Cart actions ------------------------------------------------------------------------------
    const flash = (productId: number) => {
        highlightN.current += 1;
        setHighlight({ productId, n: highlightN.current });
    };

    const addProduct = useCallback(
        (product: CatalogProduct, qtyMilli = 1000, pack: CatalogPack | null = null): boolean => {
            if (commit.busy) {
                setMessage({ text: 'Memeriksa transaksi sebelumnya…', tone: 'warning' });
                return false;
            }
            const reason = unsellableReason(product);
            if (reason) {
                // IS-12: a sellable product without a price offers Isi harga next to the message.
                setPricePrompt(product.sellable && product.price <= 0 ? product : null);
                setMessage({ text: reason, tone: 'error' });
                playSound('error');
                return false;
            }
            const counted = applyMultiplier(qtyMilli, multiplier, product.allowsDecimal);
            if (!counted.ok) {
                // Decimals only for decimal units: refuse the add and drop the multiplier, so the next scan is plain.
                setMultiplier(null);
                setMessage({ text: MULTIPLIER_INVALID, tone: 'error' });
                playSound('error');
                return false;
            }
            qtyMilli = counted.qtyMilli;
            setMultiplier(null);
            setResult(null);
            setBanner(null);
            setMessage(null);
            const next = addQty(linesRef.current, product.id, qtyMilli);
            apply(next);
            const now = next.find((l) => l.productId === product.id)?.qtyMilli ?? qtyMilli;
            flash(product.id);
            setAnnounce(`${product.name}, jumlah ${formatQty(now)}`);
            playSound('success');
            if (pack) toast(`+${formatQty(qtyMilli)} ${product.unit} (1 ${pack.name})`);
            refocus();
            return true;
        },
        [apply, commit, multiplier, refocus],
    );

    const addFound = (found: Found) =>
        addProduct(found.product, found.pack ? found.pack.factorMilli : 1000, found.pack);

    const setQuantity = (productId: number, qtyMilli: number) => {
        apply(setQty(linesRef.current, productId, qtyMilli));
        flash(productId);
    };

    const removeProduct = (productId: number) => {
        const at = linesRef.current.findIndex((l) => l.productId === productId);
        if (at === -1) return;
        const line = linesRef.current[at];
        const name = index.byId.get(productId)?.name;
        apply(removeLine(linesRef.current, productId));
        // A discount belongs to a cart with items: emptying the cart drops it, and Urungkan brings it back.
        const droppedDiscount = linesRef.current.length === 0 ? discountRef.current : null;
        if (droppedDiscount) setDiscount(null);
        setNotSellable((m) => {
            const n = new Map(m);
            n.delete(productId);
            return n;
        });
        toast('Dihapus', {
            description: name,
            duration: 6000,
            action: {
                label: 'Urungkan',
                onClick: () => {
                    if (linesRef.current.some((l) => l.productId === productId)) return;
                    const next = [...linesRef.current];
                    next.splice(Math.min(at, next.length), 0, line);
                    apply(next);
                    if (droppedDiscount && discountRef.current === null) setDiscount(droppedDiscount);
                    flash(productId);
                },
            },
        });
        refocus();
    };

    const inc = (productId: number) => {
        const line = linesRef.current.find((l) => l.productId === productId);
        if (line) setQuantity(productId, line.qtyMilli + 1000);
    };

    const dec = (productId: number) => {
        const line = linesRef.current.find((l) => l.productId === productId);
        if (!line) return;
        if (line.qtyMilli <= 1000) removeProduct(productId);
        else setQuantity(productId, line.qtyMilli - 1000);
    };

    const clearCart = () => {
        const before = linesRef.current;
        if (before.length === 0) return;
        const droppedDiscount = discountRef.current;
        apply([]);
        setDiscount(null);
        setNotSellable(new Map());
        setSheetOpen(false);
        toast('Keranjang dikosongkan', {
            duration: 6000,
            action: {
                label: 'Urungkan',
                onClick: () => {
                    if (linesRef.current.length > 0) return;
                    apply(before);
                    if (droppedDiscount && discountRef.current === null) setDiscount(droppedDiscount);
                },
            },
        });
        refocus();
    };

    // ---- Discount (CAP-22, J-06, SCR-POS-DISCOUNT) ------------------------------------------------------
    const openDiscount = (fromSheet: boolean) => {
        reopenSheet.current = fromSheet;
        setSheetOpen(false);
        setDiscountOpen(true);
    };

    const closeDiscount = () => {
        setDiscountOpen(false);
        if (reopenSheet.current) setSheetOpen(true);
        else window.setTimeout(refocus, 0);
        reopenSheet.current = false;
    };

    const applyDiscount = (next: CartDiscount) => {
        setDiscount({ ...next, bound: next.token ? cartSignature : null });
        setAnnounce(next.approver ? `Diskon diterapkan, disetujui ${next.approver}` : 'Diskon diterapkan');
        closeDiscount();
    };

    // POS-DISCOUNT-REMOVE: the discount and its approval token go; Urungkan puts both back.
    const removeDiscount = () => {
        const removed = discountRef.current;
        if (removed === null) return;
        setDiscount(null);
        toast('Diskon dihapus', {
            duration: 6000,
            action: {
                label: 'Urungkan',
                onClick: () => {
                    if (discountRef.current === null && linesRef.current.length > 0) setDiscount(removed);
                },
            },
        });
        refocus();
    };

    // An emptied cart (the catalog pruned its last line) leaves no discount behind.
    useEffect(() => {
        if (lines.length === 0 && discountRef.current !== null) setDiscount(null);
    }, [lines.length, setDiscount]);

    // ---- Scan routing (IS-05…IS-18) ----------------------------------------------------------------
    const unknownCode = (code: string) => {
        setUnknown((u) => (u.includes(code) ? u : [...u, code]));
        setMessage({ text: `Barcode ${code} belum terdaftar.`, tone: 'error' });
        playSound('error');
    };

    const lookupOnServer = async (code: string) => {
        try {
            const { data } = await getJson<{
                product: {
                    id: number;
                    code: string;
                    name: string;
                    price: number;
                    isActive: boolean;
                    sellable: boolean;
                };
            }>(catalogLookup.url({ query: { code } }));
            const fresh = await loadCatalog();
            const hit = fresh ? lookupCode(buildIndex(fresh), code) : null;
            if (hit) {
                addFound(hit);
                return;
            }
            const p = data.product;
            const text = !p.isActive
                ? `${p.name} nonaktif.`
                : !p.sellable
                  ? `${p.name} bukan barang jual.`
                  : p.price <= 0
                    ? `${p.name} belum punya harga jual.`
                    : `${p.name} belum bisa ditambahkan. Muat ulang halaman.`;
            setMessage({ text, tone: 'error' });
            playSound('error');
        } catch (e) {
            if (e instanceof HttpError && e.status === 404) unknownCode(code);
            else {
                setMessage({ text: 'Tidak bisa memeriksa barcode. Periksa koneksi.', tone: 'error' });
                playSound('error');
            }
        }
    };

    const handleCode = (code: string) => {
        if (!catalog) {
            setMessage({ text: 'Katalog masih dimuat. Coba lagi sebentar.', tone: 'warning' });
            return;
        }
        const hit = lookupCode(index, code);
        if (hit) addFound(hit);
        else void lookupOnServer(code);
    };

    // ---- Quick registration (CAP-11, SCR-QREG) and the one-line correction (BR-16) -------------------
    const openRegister = (code: string, priceFor: CatalogProduct | null = null) => {
        setRegistering({ code, priceFor });
    };

    const closeRegister = () => {
        setRegistering(null);
        window.setTimeout(refocus, 0);
    };

    // QREG ok: the catalog is refreshed, then the registered product is added like a scan of its barcode.
    const afterRegister = async (code: string, reply: QregReply) => {
        setRegistering(null);
        setUnknown((u) => u.filter((c) => c !== code));
        setPricePrompt(null);
        setMessage(null);
        const fresh = await loadCatalog();
        const idx = fresh ? buildIndex(fresh) : null;
        const product = idx?.byId.get(reply.product_id);
        if (idx && product) {
            const hit = reply.barcode ? lookupCode(idx, reply.barcode) : null;
            addFound(hit && hit.product.id === product.id ? hit : { product, pack: null, match: 'code' });
            return;
        }
        setMessage({
            text: `${reply.name} sudah terdaftar, tetapi belum bisa ditambahkan. Muat ulang halaman.`,
            tone: 'warning',
        });
        refocus();
    };

    const openCorrect = (productId: number) => {
        reopenSheet.current = sheetOpen;
        setSheetOpen(false);
        setCorrecting(productId);
    };

    const closeCorrect = () => {
        setCorrecting(null);
        if (reopenSheet.current) setSheetOpen(true);
        else window.setTimeout(refocus, 0);
        reopenSheet.current = false;
    };

    // POS-LINE-CORRECT ok: the balance is what was counted, so the flag clears (or shows the new quantity).
    const afterCorrect = (reply: CorrectionReply) => {
        patchCatalog(new Set([reply.product_id]), (p) => ({ ...p, stockMilli: reply.counted_qty_milli }));
        setAnnounce(`Stok ${reply.produk} dikoreksi`);
        closeCorrect();
        void loadCatalog();
    };

    const flashIgnored = () => {
        setScanIgnored(true);
        window.clearTimeout(ignoredTimer.current);
        ignoredTimer.current = window.setTimeout(() => setScanIgnored(false), IGNORED_MS);
    };

    useScanner({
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
            // IS-15: a scan never lands behind a dialog.
            if (isDialogOpen()) {
                flashIgnored();
                return;
            }
            handleCode(norm.code);
        },
    });

    // POS-MULTIPLIER: `n*` typed in the field sets the multiplier (chip "xn"); an invalid one says so.
    const typedMultiplier = (text: string): boolean => {
        const typed = readTypedMultiplier(text);
        if (typed.kind === 'none') return false;
        if (typed.kind === 'invalid') {
            setMessage({ text: MULTIPLIER_INVALID, tone: 'error' });
            playSound('error');
        } else {
            setMultiplier(typed.milli);
            setMessage(null);
        }
        return true;
    };

    const typedExact = (text: string): boolean => {
        const norm = normalizeCode(text);
        if (!norm.ok || !catalog) return false;
        const hit = lookupCode(index, norm.code);
        if (!hit) return false;
        addFound(hit);
        return true;
    };

    // ---- Checkout (CS-01…CS-06, RC-01, RC-08) ---------------------------------------------------------
    const printReceipt = async (copy: boolean, number: string) => {
        const url = withPaperWidth(receipt.url({ number }) + (copy ? '?copy=1' : ''));
        const outcome = await printUrl(url, refocus);
        setPrintFailed(outcome === 'failed');
    };

    const showSale = (reply: CheckoutReply) => {
        const sale = toResult(reply);
        setResult(sale);
        setPrintFailed(false);
        setPayOpen(false);
        setSheetOpen(false);
        setPayNotice(null);
        setFieldErrors({});
        setBanner(null);
        setMessage(null);
        setNotSellable(new Map());
        setChangedPrices(new Set());
        apply([]);
        setDiscount(null);
        setAnnounce(`Transaksi selesai ${sale.number}`);
        playSound('success');
        void loadCatalog();
        if (device.autoPrint) void printReceipt(false, sale.number);
        refocus();
    };

    const handleOutcome = (out: CommitOutcome<CheckoutReply>) => {
        switch (out.kind) {
            case 'success':
                showSale(out.result);
                return;
            case 'not-recorded':
                setPayNotice({ tone: 'info', text: 'Belum tercatat. Coba lagi.' });
                if (!payOpen) toast.info('Belum tercatat. Coba lagi.');
                return;
            case 'rejected':
                break;
            default:
                return;
        }

        const e = out.error as HttpError;
        const details = (e.body?.details ?? {}) as { lines?: Record<string, unknown>[] };
        const detailLines = Array.isArray(details.lines) ? details.lines : [];

        switch (e.code) {
            case 'PRICE_CHANGED': {
                const prices = new Map(detailLines.map((l) => [Number(l.product_id), Number(l.price)]));
                patchCatalog(new Set(prices.keys()), (p) => ({ ...p, price: prices.get(p.id) ?? p.price }));
                setChangedPrices(new Set(prices.keys()));
                setPayOpen(false);
                setBanner({
                    tone: 'warning',
                    text: `Harga ${prices.size} barang berubah. Periksa dengan pelanggan, lalu bayar lagi.`,
                });
                playSound('warning');
                return;
            }
            case 'INSUFFICIENT_STOCK': {
                const avail = new Map(detailLines.map((l) => [Number(l.product_id), Number(l.available_milli)]));
                patchCatalog(new Set(avail.keys()), (p) => ({ ...p, stockMilli: avail.get(p.id) ?? p.stockMilli }));
                setBlocksNegative(true);
                setPayOpen(false);
                const first = detailLines[0];
                setBanner({
                    tone: 'error',
                    text: first
                        ? `Stok ${String(first.produk)} tidak cukup. Tersedia ${formatQty(Number(first.available_milli))}.`
                        : e.message,
                });
                playSound('error');
                return;
            }
            case 'PRODUCT_NOT_SELLABLE': {
                setNotSellable(new Map(detailLines.map((l) => [Number(l.product_id), String(l.alasan)])));
                setPayOpen(false);
                const first = detailLines[0];
                setBanner({
                    tone: 'error',
                    text: first ? `${String(first.produk)} belum bisa dijual: ${String(first.alasan)}.` : e.message,
                });
                playSound('error');
                return;
            }
            case 'SHIFT_NOT_OPEN':
            case 'SHIFT_COUNTED':
                setPayOpen(false);
                setBanner({ tone: 'error', text: e.message });
                window.location.reload();
                return;
            case 'APPROVAL_REQUIRED':
            case 'APPROVAL_INVALID': {
                // RC-06 (J-06): an approval that expired, was used or never given is asked again, then payment goes on.
                const given = (details as { approvers?: Approver[] }).approvers;
                if (given) setAskers(given);
                const current = discountRef.current;
                if (current) setDiscount({ ...current, token: null, approver: null, bound: null });
                setPayOpen(false);
                setRenewOpen(true);
                playSound('warning');
                return;
            }
            case 'FORBIDDEN':
                if (discountRef.current) {
                    // KASIR_DISCOUNT went off, or the role lost pos.discount, since this page loaded.
                    setPayOpen(false);
                    setDiscount(null);
                    setBanner({ tone: 'error', text: 'Diskon tidak tersedia lagi. Diskon dihapus dari keranjang.' });
                    playSound('error');
                    return;
                }
                setPayNotice({ tone: 'error', text: e.message });
                return;
            case 'VALIDATION': {
                const fields: Record<string, string> = {};
                for (const [k, v] of Object.entries(e.body?.fields ?? {}))
                    fields[k] = String(Array.isArray(v) ? v[0] : v);
                setFieldErrors(fields);
                setPayNotice({ tone: 'error', text: e.message });
                return;
            }
            default:
                setPayNotice({ tone: 'error', text: e.message });
        }
    };

    const submitPayment = async (payments: CheckoutPayment[]) => {
        setPayNotice(null);
        setFieldErrors({});
        handleOutcome(
            await commit.submit({
                lines: toCheckoutLines(linesRef.current, index.byId),
                payments,
                ...toCheckoutDiscount(discountRef.current),
            }),
        );
    };

    const recheck = async () => handleOutcome(await commit.check());

    // RC-04: a pending checkout key is checked before the cart can be edited.
    const outcomeRef = useRef(handleOutcome);
    useEffect(() => {
        outcomeRef.current = handleOutcome;
    });
    useEffect(() => {
        void commit.check().then((out) => outcomeRef.current(out));
    }, [commit]);

    const openPay = () => {
        // A Kasir's discount whose approval was dropped is approved again before the payment opens (J-06).
        if (discountRef.current !== null && !discountDirect && discountRef.current.token === null) {
            setSheetOpen(false);
            setRenewOpen(true);
            return;
        }
        setBanner(null);
        setChangedPrices(new Set());
        setPayNotice(null);
        setFieldErrors({});
        setSheetOpen(false);
        setPayKey((k) => k + 1);
        setPayOpen(true);
    };

    const closePay = () => {
        setPayOpen(false);
        window.setTimeout(refocus, 0);
    };

    // ---- Derived UI state --------------------------------------------------------------------------
    const flags = useMemo(() => {
        const map = new Map<number, string>();
        for (const { line, product } of rows) {
            const short = stockShortage(line, product, blocksNegative);
            if (short !== null)
                map.set(product.id, `Stok tidak cukup (tersedia ${formatQtyUnit(short, product.unit)})`);
            else if (notSellable.has(product.id))
                map.set(product.id, `Belum bisa dijual: ${notSellable.get(product.id)}`);
        }
        return map;
    }, [rows, blocksNegative, notSellable]);

    // POS-LINE-CORRECT: only for a stock shortage the outlet blocks, and only for who may count and post.
    const correctable = useMemo(() => {
        const set = new Set<number>();
        if (!online || !allowed('stock.count+stock.count_post')) return set;
        for (const { line, product } of rows)
            if (stockShortage(line, product, blocksNegative) !== null) set.add(product.id);
        return set;
    }, [rows, blocksNegative, online, allowed]);

    const stockFlagged = rows.some(({ line, product }) => stockShortage(line, product, blocksNegative) !== null);
    let payReason: string | null = null;
    if (rows.length === 0) payReason = 'Keranjang masih kosong';
    else if (stockFlagged) payReason = 'Ada barang dengan stok tidak cukup';
    else if (notSellable.size > 0 && rows.some((r) => notSellable.has(r.product.id)))
        payReason = 'Ada barang yang belum bisa dijual';
    else if (discountIssue) payReason = discountIssue;
    else if (!online) payReason = 'Menunggu koneksi';
    else if (locked) payReason = 'Memeriksa transaksi sebelumnya';

    // POS-KEY-F9: opens the payment dialog under the same conditions as Bayar, else says why not (same text as under the button).
    const payKeyRef = useRef<() => void>(() => undefined);
    useEffect(() => {
        payKeyRef.current = () => {
            if (payReason === null) openPay();
            else {
                setMessage({ text: payReason, tone: 'warning' });
                setAnnounce(`Belum bisa membayar: ${payReason}`);
            }
        };
    });
    useEffect(() => {
        const onKeyDown = (e: KeyboardEvent) => {
            if (!isPayKey(e, isDialogOpen())) return;
            e.preventDefault();
            payKeyRef.current();
        };
        window.addEventListener('keydown', onKeyDown);
        return () => window.removeEventListener('keydown', onKeyDown);
    }, []);

    const discountView: DiscountView | null = discount
        ? {
              type: discount.type,
              value: discount.value,
              amount: discountCut,
              approver: discount.approver,
              problem: discountIssue,
              needsApproval: !discountDirect && discount.token === null,
          }
        : null;
    const summary: SummaryProps = {
        subtotal,
        discount: discountView,
        canDiscount,
        onDiscount: () => openDiscount(false),
        onRemoveDiscount: removeDiscount,
    };

    const lineProps = {
        rows,
        flags,
        changedPrices,
        highlight,
        locked,
        thumbSize: (isPhone ? 40 : 48) as 40 | 48,
        onInc: inc,
        onDec: dec,
        onEdit: setEditing,
        onRemove: removeProduct,
        correctable,
        onCorrect: openCorrect,
    };

    const categoriesOnGrid = useMemo(() => {
        const used = new Set((catalog ?? []).filter((p) => unsellableReason(p) === null).map((p) => p.categoryId));
        return categories.filter((c) => used.has(c.id));
    }, [catalog, categories]);

    const correctingProduct = correcting !== null ? (index.byId.get(correcting) ?? null) : null;
    const editingProduct = editing !== null ? (index.byId.get(editing) ?? null) : null;
    const editingLine = editing !== null ? lines.find((l) => l.productId === editing) : undefined;

    const resultPanel = result && (
        <ResultPanel
            result={result}
            autoPrint={device.autoPrint}
            canReprint={canReprint}
            printFailed={printFailed}
            receiptUrl={withPaperWidth(receipt.url({ number: result.number }))}
            onPrint={(copy) => void printReceipt(copy, result.number)}
            onNewSale={() => {
                setResult(null);
                refocus();
            }}
        />
    );

    return (
        <>
            <Head title="Kasir" />
            <div className="md:grid md:h-[calc(100dvh-1.25rem)] md:grid-cols-[minmax(0,1fr)_320px] md:overflow-hidden xl:grid-cols-[minmax(0,1fr)_400px]">
                <section aria-label="Katalog" className="min-w-0 px-4 py-4 md:overflow-y-auto md:p-6 md:pr-5">
                    <div className="flex flex-wrap items-center justify-between gap-2 max-md:sr-only md:mb-4">
                        <h1 className="text-title-page">
                            Kasir <span className="font-normal text-muted-foreground">· {outlet.name}</span>
                        </h1>
                        <ShiftChip className="max-md:hidden" />
                    </div>

                    <div className="grid gap-3">
                        <ScanField
                            inputRef={scanRef}
                            products={catalog ?? []}
                            disabled={false}
                            disabledReason={null}
                            scannerAttached={device.scannerAttached}
                            hint={lines.length === 0 && !result ? 'Scan barang pertama.' : null}
                            message={message}
                            onExact={typedExact}
                            onMiss={handleCode}
                            onPick={(p) => addProduct(p)}
                            onTyping={() => message && setMessage(null)}
                            multiplier={multiplier}
                            onTypedMultiplier={typedMultiplier}
                            onClearMultiplier={() => {
                                setMultiplier(null);
                                refocus();
                            }}
                        />

                        {pricePrompt && message?.text === unsellableReason(pricePrompt) && (
                            <div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    data-action="POS-UNKNOWN-REGISTER"
                                    aria-label={`Isi harga ${pricePrompt.name}`}
                                    disabled={!online || locked}
                                    onClick={() => openRegister(pricePrompt.code, pricePrompt)}
                                >
                                    Isi harga
                                </Button>
                            </div>
                        )}

                        {locked && !payOpen && (
                            <Banner tone="warning">
                                {sessionState === 'locked' ? (
                                    <>
                                        <span>
                                            Belum bisa memastikan transaksi sebelumnya tercatat. Layar dikunci supaya
                                            tidak dobel.
                                        </span>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            data-action="POS-PENDING-RECHECK"
                                            onClick={() => void recheck()}
                                            className="w-fit"
                                        >
                                            Periksa lagi
                                        </Button>
                                    </>
                                ) : (
                                    <span>Memeriksa transaksi sebelumnya…</span>
                                )}
                            </Banner>
                        )}
                        {stale && ownShift && (
                            <Banner tone="warning">
                                <span>
                                    Shift ini dibuka sejak {formatDateTime(ownShift.openedAt)}. Jika uang laci sudah
                                    disetor, tutup shift dulu.
                                </span>
                                <div className="flex flex-wrap gap-2">
                                    <Button
                                        asChild
                                        variant="outline"
                                        size="sm"
                                        className="bg-background text-foreground"
                                    >
                                        <Link
                                            href={closeEdit.url({ shift: ownShift.id })}
                                            data-action="POS-STALE-CLOSE"
                                        >
                                            Tutup shift
                                        </Link>
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        data-action="POS-STALE-CONTINUE"
                                        className="bg-background text-foreground"
                                        onClick={() => {
                                            try {
                                                sessionStore()?.setItem(staleKey, '1');
                                            } catch {
                                                // Hidden for this page view only when the storage is blocked.
                                            }
                                            setStaleDismissed(true);
                                        }}
                                    >
                                        Lanjutkan
                                    </Button>
                                </div>
                            </Banner>
                        )}
                        {banner && <Banner tone={banner.tone}>{banner.text}</Banner>}
                        {catalogFailed && !catalog && (
                            <Banner tone="warning">
                                <span>Katalog belum bisa dimuat. Periksa koneksi; akan dicoba lagi otomatis.</span>
                            </Banner>
                        )}

                        {unknown.length > 0 && (
                            <div className="rounded-lg border border-warning/40 bg-warning-tint px-3 py-2 text-sm">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <button
                                        type="button"
                                        data-action="POS-UNKNOWN-VIEW"
                                        aria-expanded={unknownOpen}
                                        onClick={() => setUnknownOpen((o) => !o)}
                                        className="inline-flex min-h-11 items-center gap-2 font-medium text-warning md:min-h-9"
                                    >
                                        <TriangleAlert className="size-4" aria-hidden />
                                        {unknown.length} barang belum terdaftar
                                    </button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        data-action="POS-UNKNOWN-SEARCH"
                                        onClick={() => scanRef.current?.focus()}
                                    >
                                        Cari manual
                                    </Button>
                                </div>
                                <ul className="mt-1 divide-y">
                                    {(unknownOpen ? unknown : unknown.slice(-1)).map((code) => (
                                        <UnknownRow
                                            key={code}
                                            code={code}
                                            saleNumber={parseSaleNumber(code, outlet.code)}
                                            canRegister={online && !locked}
                                            onRegister={() => openRegister(code)}
                                            onDismiss={() => setUnknown((u) => u.filter((c) => c !== code))}
                                        />
                                    ))}
                                </ul>
                            </div>
                        )}

                        {(categoriesOnGrid.length > 0 || catalog === null) && (
                            <CategoryChips categories={categoriesOnGrid} selected={category} onSelect={setCategory} />
                        )}
                    </div>

                    <div className="mt-4 pb-4">
                        {isPhone && resultPanel ? (
                            resultPanel
                        ) : catalog === null ? (
                            <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-4" aria-busy="true">
                                {Array.from({ length: 6 }, (_, i) => (
                                    <Skeleton key={i} className="h-48 rounded-lg" />
                                ))}
                            </div>
                        ) : (
                            <ProductGrid
                                products={catalog}
                                category={category}
                                inCart={inCart}
                                blocksNegative={blocksNegative}
                                disabled={locked}
                                onAdd={(p) => addProduct(p)}
                            />
                        )}
                    </div>
                </section>

                {!isPhone && (
                    <aside aria-label="Keranjang" className="flex min-h-0 flex-col border-l bg-background md:h-full">
                        {resultPanel ?? (
                            <CartPanel
                                itemCount={count}
                                total={total}
                                summary={summary}
                                reason={payReason}
                                locked={locked}
                                empty={rows.length === 0}
                                lines={lineProps}
                                onClear={clearCart}
                                onPay={openPay}
                            />
                        )}
                    </aside>
                )}
            </div>

            {isPhone && !result && (
                <PhoneBar
                    itemCount={count}
                    total={total}
                    reason={payReason}
                    onOpenCart={() => setSheetOpen(true)}
                    onPay={openPay}
                />
            )}

            {isPhone && (
                <CartSheet
                    open={sheetOpen && rows.length > 0}
                    onOpenChange={(open) => {
                        setSheetOpen(open);
                        if (!open) window.setTimeout(refocus, 0);
                    }}
                    itemCount={count}
                    total={total}
                    summary={{ ...summary, onDiscount: () => openDiscount(true) }}
                    locked={locked}
                    lines={lineProps}
                    scanIgnored={scanIgnored}
                    onClear={clearCart}
                />
            )}

            <PayDialog
                key={payKey}
                open={payOpen}
                onClose={closePay}
                total={total}
                discount={discountCut}
                methods={methods}
                state={sessionState}
                notice={payNotice}
                fieldErrors={fieldErrors}
                scanIgnored={scanIgnored}
                onSubmit={(payments) => void submitPayment(payments)}
                onRecheck={() => void recheck()}
            />

            {discountOpen && (
                <DiscountDialog
                    subtotal={subtotal}
                    lines={checkoutLines}
                    direct={discountDirect}
                    approvers={askers}
                    scanIgnored={scanIgnored}
                    onApply={applyDiscount}
                    onClose={closeDiscount}
                />
            )}

            {renewOpen && discount && (
                <ApprovalDialog
                    action="pos.discount"
                    binds={approvalBinds(discount, checkoutLines)}
                    summary={approvalSummary(discount, subtotal, checkoutLines.length)}
                    approvers={askers}
                    onBack={() => setRenewOpen(false)}
                    onApproved={(approved) => {
                        const current = discountRef.current;
                        if (current)
                            setDiscount({
                                ...current,
                                token: approved.token,
                                approver: approved.approver,
                                bound: cartSignature,
                            });
                        setRenewOpen(false);
                        openPay();
                    }}
                />
            )}

            <LineEditor
                product={editingProduct}
                qtyMilli={editingLine?.qtyMilli ?? 0}
                scanIgnored={scanIgnored}
                onClose={() => {
                    setEditing(null);
                    window.setTimeout(refocus, 0);
                }}
                onSave={(milli) => {
                    if (editing !== null) setQuantity(editing, milli);
                    setEditing(null);
                    window.setTimeout(refocus, 0);
                }}
            />

            {registering && (
                <QregDialog
                    context="pos"
                    code={registering.code}
                    priceFor={registering.priceFor}
                    defaultQtyMilli={multiplier}
                    products={catalog ?? []}
                    units={qregLists.units}
                    categories={qregLists.categories}
                    onDone={(reply) => void afterRegister(registering.code, reply)}
                    onBack={closeRegister}
                />
            )}

            {correctingProduct && (
                <StockCorrectDialog product={correctingProduct} onDone={afterCorrect} onBack={closeCorrect} />
            )}

            <div aria-live="polite" role="status" className="sr-only">
                {announce}
            </div>
        </>
    );
}

/**
 * One code of the "belum terdaftar" list (IS-11): Daftarkan opens SCR-QREG (a Kasir goes through the approval), a code
 * shaped like this outlet's sale number offers Buka transaksi instead, Tutup drops it from the list.
 */
function UnknownRow({
    code,
    saleNumber,
    canRegister,
    onRegister,
    onDismiss,
}: {
    code: string;
    saleNumber: string | null;
    canRegister: boolean;
    onRegister: () => void;
    onDismiss: () => void;
}) {
    return (
        <li className="flex flex-wrap items-center justify-between gap-2 py-1">
            <span className="tabular min-w-0 break-all">{code}</span>
            <span className="flex shrink-0 items-center gap-1">
                {saleNumber ? (
                    <Button asChild variant="outline" size="sm">
                        <Link href={salesIndex.url({ query: { q: code } })} data-action="POS-OPEN-RECEIPT">
                            Buka transaksi {saleNumber}
                        </Link>
                    </Button>
                ) : (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        data-action="POS-UNKNOWN-REGISTER"
                        aria-label={`Daftarkan ${code}`}
                        disabled={!canRegister}
                        onClick={onRegister}
                    >
                        Daftarkan
                    </Button>
                )}
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    data-action="POS-UNKNOWN-DISMISS"
                    aria-label={`Tutup ${code}`}
                    onClick={onDismiss}
                >
                    Tutup
                </Button>
            </span>
        </li>
    );
}

/** POS-LINE-EDIT: set a line quantity; whole numbers for whole units, up to three decimals otherwise (BR-02). */
function LineEditor({
    product,
    qtyMilli,
    scanIgnored,
    onClose,
    onSave,
}: {
    product: CatalogProduct | null;
    qtyMilli: number;
    scanIgnored: boolean;
    onClose: () => void;
    onSave: (milli: number) => void;
}) {
    return (
        <ResponsiveDialog
            open={product !== null}
            onOpenChange={(open) => !open && onClose()}
            title="Ubah jumlah"
            description={product?.name}
        >
            {product && (
                <LineEditorForm
                    key={product.id}
                    product={product}
                    initial={qtyMilli}
                    scanIgnored={scanIgnored}
                    onSave={onSave}
                />
            )}
        </ResponsiveDialog>
    );
}

function LineEditorForm({
    product,
    initial,
    scanIgnored,
    onSave,
}: {
    product: CatalogProduct;
    initial: number;
    scanIgnored: boolean;
    onSave: (milli: number) => void;
}) {
    const [text, setText] = useState(qtyToInput(initial));
    const [error, setError] = useState<string | undefined>();

    const save = () => {
        const milli = parseQty(text, product.allowsDecimal);
        if (milli === null || milli <= 0 || milli > MAX_LINE_QTY_MILLI) {
            setError('Jumlah tidak valid.');
            return;
        }
        onSave(milli);
    };

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                save();
            }}
            className="grid gap-4 pt-1"
        >
            <Field label={`Jumlah (${product.unit})`} error={error}>
                <Input
                    name="qty"
                    data-action="POS-LINE-EDIT"
                    inputMode={product.allowsDecimal ? 'decimal' : 'numeric'}
                    autoComplete="off"
                    value={text}
                    onChange={(e) => {
                        setText(e.target.value);
                        setError(undefined);
                    }}
                    onFocus={(e) => e.target.select()}
                    autoFocus
                />
            </Field>
            {scanIgnored && (
                <p role="status" className="text-sm text-warning">
                    Scan diabaikan. Selesaikan atau tutup jendela ini dulu.
                </p>
            )}
            <Button
                type="submit"
                size="lg"
                data-action="POS-LINE-EDIT"
                className="w-full md:w-auto md:justify-self-end"
            >
                Simpan
            </Button>
        </form>
    );
}

PosIndex.layout = { title: 'Kasir', task: true, rail: true };
