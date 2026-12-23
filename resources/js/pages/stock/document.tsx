import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { type ReactNode, useState } from 'react';

import { DataList } from '@/components/app/data-list';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
import type { Approver } from '@/components/approvals/approval-dialog';
import { ReceiptCancelDialog } from '@/components/stock/receipt-cancel-dialog';
import { Alert } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate, formatDateTime, formatMoney, formatQty, formatQtyUnit } from '@/lib/format';
import { reasonLabel } from '@/lib/issuing';
import { signedQty } from '@/lib/counting';
import { index as documentsIndex, show as documentShow } from '@/routes/stock/documents';
import { create as issueCreate } from '@/routes/stock/issue';
import { show as itemShow } from '@/routes/stock/items';

type DocType = 'TB' | 'BK' | 'SO';
type Doc = {
    id: number;
    type: DocType;
    number: string;
    status: string;
    date: string;
    postedAt: string | null;
    supplier: string | null;
    reference: string | null;
    reason: string | null;
    note: string | null;
    user: string;
    total: number | null;
    /** Lines the total leaves out for this viewer: no purchase price was entered (R8). */
    unpriced: number;
    cancelledAt: string | null;
    /** The receipt a BK cancels or returns goods of (KASIR-GAP-002). */
    source: string | null;
    /** On a receipt: the BKs that cancel it or return goods of it. */
    related: { number: string; reason: string }[];
};
type Line = {
    no: number;
    productId: number;
    name: string;
    code: string;
    photo: string | null;
    unit: string;
    pack: string | null;
    factorMilli: number;
    enteredMilli: number;
    qtyMilli: number;
    unitCost: number | null;
    value: number | null;
    costMissing: boolean;
};

/** A line of a count (SO): system quantity at the count, counted and the difference applied; a cancelled one only counted (BR-16). */
type CountLine = {
    productId: number;
    name: string;
    code: string;
    photo: string | null;
    unit: string;
    systemMilli: number | null;
    countedMilli: number;
    deltaMilli: number | null;
};

type Props = {
    document: Doc;
    lines: Line[];
    showCost: boolean;
    countLines: CountLine[];
    can: { cancel: boolean; cancelDirect: boolean; cancelReason: string | null; supplierReturn: boolean };
    /** Owners who can approve DOC-CANCEL; empty when the viewer cancels directly or no Owner has a PIN yet. */
    approvers: Approver[];
};

const TYPE_LABEL: Record<DocType, string> = { TB: 'Penerimaan', BK: 'Pengeluaran', SO: 'Hitung stok' };

/** What the line did to the stock: a receipt adds, an issue removes, a count shows its signed difference. */
function effect(type: DocType, l: Line): string {
    const sign = type === 'BK' ? (l.qtyMilli > 0 ? '-' : '') : l.qtyMilli > 0 ? '+' : '';
    return `${sign}${formatQtyUnit(l.qtyMilli, l.unit)}`;
}

function entered(l: Line): string {
    return l.pack ? `${formatQty(l.enteredMilli)} ${l.pack}` : formatQtyUnit(l.enteredMilli, l.unit);
}

function Item({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="mt-0.5 text-sm break-words">{children}</dd>
        </div>
    );
}

/** SCR-DOC, Detail dokumen: the header and lines of one posted or cancelled stock document, with costs only when allowed (R8). */
export default function StockDocument({ document: doc, lines, showCost, countLines, can, approvers }: Props) {
    const [cancelling, setCancelling] = useState(false);
    const columns = [
        {
            key: 'name',
            label: 'Produk',
            cell: (l: Line) => (
                <span className="flex items-center gap-3">
                    <ProductThumb key={l.photo ?? 'none'} src={l.photo} size={32} />
                    <span className="block min-w-0">
                        {l.name}
                        <span className="block text-xs font-normal text-muted-foreground">{l.code}</span>
                    </span>
                </span>
            ),
        },
        { key: 'entered', label: 'Jumlah', align: 'right' as const, cell: (l: Line) => entered(l) },
        {
            key: 'effect',
            label: 'Efek stok',
            align: 'right' as const,
            cell: (l: Line) => effect(doc.type, l),
        },
        ...(showCost
            ? [
                  {
                      key: 'cost',
                      label: 'Harga beli',
                      align: 'right' as const,
                      cell: (l: Line) =>
                          l.costMissing ? (
                              <Badge className="border-transparent bg-warning-tint text-warning">
                                  Tanpa harga beli
                              </Badge>
                          ) : l.unitCost !== null ? (
                              `${formatMoney(l.unitCost)} / ${l.pack ?? l.unit}`
                          ) : (
                              '—'
                          ),
                  },
                  {
                      key: 'value',
                      label: 'Nilai',
                      align: 'right' as const,
                      cell: (l: Line) => (l.value !== null ? formatMoney(l.value) : '—'),
                  },
              ]
            : []),
    ];

    return (
        <PageBody width="reading">
            <Head title={doc.number} />
            <PageHeader
                title={doc.number}
                context={`${TYPE_LABEL[doc.type]} · ${formatDate(doc.date)}`}
                actions={
                    <>
                        <Button asChild variant="outline">
                            <Link href={documentsIndex.url()} data-action="DOC-BACK">
                                <ArrowLeft aria-hidden />
                                Kembali
                            </Link>
                        </Button>
                        {can.supplierReturn && (
                            <Button asChild variant="outline">
                                <Link
                                    href={issueCreate.url({ query: { receipt: doc.number } })}
                                    data-action="DOC-SUPPLIER-RETURN"
                                >
                                    Retur ke pemasok
                                </Link>
                            </Button>
                        )}
                        {(can.cancel || can.cancelReason !== null) && (
                            <Button
                                type="button"
                                variant="outline"
                                className="text-destructive"
                                data-action="DOC-CANCEL"
                                disabled={!can.cancel}
                                aria-describedby={can.cancelReason ? 'doc-cancel-reason' : undefined}
                                onClick={() => setCancelling(true)}
                            >
                                Batal penerimaan
                            </Button>
                        )}
                    </>
                }
            />

            {can.cancelReason && (
                <Alert
                    id="doc-cancel-reason"
                    role="status"
                    className="mb-4 border-warning/40 bg-warning-tint text-warning"
                >
                    <div className="col-start-2 flex flex-wrap items-center justify-between gap-2 text-sm">
                        <span>{can.cancelReason}</span>
                        {can.supplierReturn && (
                            <Link
                                href={issueCreate.url({ query: { receipt: doc.number } })}
                                data-action="DOC-SUPPLIER-RETURN"
                                className="font-medium underline underline-offset-4"
                            >
                                Retur ke pemasok
                            </Link>
                        )}
                    </div>
                </Alert>
            )}

            <dl className="mb-6 grid grid-cols-2 gap-x-4 gap-y-3 rounded-[10px] border p-4 md:grid-cols-3">
                <Item label="Status">
                    {doc.status === 'POSTED' ? (
                        doc.type === 'SO' ? (
                            'Diposting'
                        ) : (
                            'Tersimpan'
                        )
                    ) : (
                        <Badge className="border-transparent bg-muted text-muted-foreground">Dibatalkan</Badge>
                    )}
                </Item>
                {doc.postedAt && <Item label="Waktu">{formatDateTime(doc.postedAt)}</Item>}
                {doc.cancelledAt && <Item label="Dibatalkan">{formatDateTime(doc.cancelledAt)}</Item>}
                {doc.source && (
                    <Item label="Penerimaan asal">
                        <DocLink number={doc.source} />
                    </Item>
                )}
                {doc.related.length > 0 && (
                    <Item label={doc.status === 'CANCELLED' ? 'Dibatalkan dengan' : 'Retur ke pemasok'}>
                        <span className="flex flex-wrap gap-x-3">
                            {doc.related.map((r) => (
                                <span key={r.number}>
                                    <DocLink number={r.number} />
                                    {doc.status !== 'CANCELLED' || r.reason !== 'batal_penerimaan'
                                        ? ` (${reasonLabel(r.reason) ?? r.reason})`
                                        : ''}
                                </span>
                            ))}
                        </span>
                    </Item>
                )}
                <Item label="Dibuat oleh">{doc.user}</Item>
                {doc.supplier && <Item label="Pemasok">{doc.supplier}</Item>}
                {doc.reference && <Item label="No. surat jalan">{doc.reference}</Item>}
                {doc.reason && <Item label="Alasan">{reasonLabel(doc.reason) ?? doc.reason}</Item>}
                {doc.note && <Item label="Catatan">{doc.note}</Item>}
                {showCost && doc.total !== null && (
                    <Item label="Total nilai">
                        <span className="tabular font-medium" data-testid="doc-total">
                            {formatMoney(doc.total)}
                        </span>
                        {doc.unpriced > 0 && (
                            <span className="block text-xs text-muted-foreground" data-testid="doc-unpriced">
                                Belum termasuk {doc.unpriced} baris tanpa harga beli
                            </span>
                        )}
                    </Item>
                )}
            </dl>

            <h2 className="text-title-section mb-2">Baris dokumen</h2>
            {doc.type === 'SO' ? (
                <CountLines rows={countLines} />
            ) : (
                <DataList
                    rows={lines}
                    from={1}
                    rowKey={(l) => l.no}
                    href={(l) => itemShow.url({ product: l.productId })}
                    openAction="DOC-ITEM"
                    caption="Baris dokumen stok"
                    columns={columns}
                    phoneRow={(l) => ({
                        leading: <ProductThumb key={l.photo ?? 'none'} src={l.photo} size={40} />,
                        title: l.name,
                        figure: effect(doc.type, l),
                        secondary: (
                            <>
                                {entered(l)}
                                {pack(l)}
                                {showCost && l.value !== null && ` · ${formatMoney(l.value)}`}
                            </>
                        ),
                    })}
                />
            )}

            {cancelling && (
                <ReceiptCancelDialog
                    number={doc.number}
                    documentId={doc.id}
                    products={new Set(lines.map((l) => l.productId)).size}
                    needsApproval={!can.cancelDirect}
                    approvers={approvers}
                    onClose={() => setCancelling(false)}
                />
            )}
        </PageBody>
    );
}

/** DOC-SOURCE: another stock document of the outlet. */
function DocLink({ number }: { number: string }) {
    return (
        <Link
            href={documentShow.url({ number })}
            data-action="DOC-SOURCE"
            className="font-medium text-primary underline-offset-4 hover:underline"
        >
            {number}
        </Link>
    );
}

/** The counted lines of an SO: what the system held when counted, what was counted and the difference; a cancelled SO only the counted. */
function CountLines({ rows }: { rows: CountLine[] }) {
    const tone = (delta: number) =>
        delta < 0 ? 'text-destructive' : delta > 0 ? 'text-success' : 'text-muted-foreground';
    const blind = rows.every((l) => l.systemMilli === null);
    const system = (l: CountLine) => (l.systemMilli === null ? '—' : formatQtyUnit(l.systemMilli, l.unit));
    const difference = (l: CountLine) =>
        l.deltaMilli === null ? (
            '—'
        ) : (
            <span className={`font-medium ${tone(l.deltaMilli)}`}>{signedQty(l.deltaMilli)}</span>
        );
    return (
        <DataList
            rows={rows}
            from={1}
            rowKey={(l) => l.productId}
            href={(l) => itemShow.url({ product: l.productId })}
            openAction="DOC-ITEM"
            caption="Baris hitung stok"
            columns={[
                {
                    key: 'name',
                    label: 'Produk',
                    cell: (l) => (
                        <span className="flex items-center gap-3">
                            <ProductThumb key={l.photo ?? 'none'} src={l.photo} size={32} />
                            <span className="block min-w-0">
                                {l.name}
                                <span className="block text-xs font-normal text-muted-foreground">{l.code}</span>
                            </span>
                        </span>
                    ),
                },
                ...(blind ? [] : [{ key: 'system', label: 'Sistem', align: 'right' as const, cell: system }]),
                { key: 'counted', label: 'Hitung', align: 'right', cell: (l) => formatQtyUnit(l.countedMilli, l.unit) },
                ...(blind ? [] : [{ key: 'delta', label: 'Beda', align: 'right' as const, cell: difference }]),
            ]}
            phoneRow={(l) => ({
                leading: <ProductThumb key={l.photo ?? 'none'} src={l.photo} size={40} />,
                title: l.name,
                figure: blind ? formatQtyUnit(l.countedMilli, l.unit) : difference(l),
                secondary: blind ? (
                    l.code
                ) : (
                    <>
                        Sistem {system(l)} · Hitung {formatQtyUnit(l.countedMilli, l.unit)}
                    </>
                ),
            })}
        />
    );
}

/** " = 24 pcs" after a pack quantity on phones, where the effect is the figure. */
function pack(l: Line): string {
    return l.pack ? ` (${formatQty(l.factorMilli)} ${l.unit} per ${l.pack})` : '';
}

StockDocument.layout = { title: 'Detail dokumen' };
