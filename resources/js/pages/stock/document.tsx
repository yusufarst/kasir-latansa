import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import type { ReactNode } from 'react';

import { DataList } from '@/components/app/data-list';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { ProductThumb } from '@/components/app/product-thumb';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { formatDate, formatDateTime, formatMoney, formatQty, formatQtyUnit } from '@/lib/format';
import { reasonLabel } from '@/lib/issuing';
import { signedQty } from '@/lib/counting';
import { index as documentsIndex } from '@/routes/stock/documents';
import { show as itemShow } from '@/routes/stock/items';

type DocType = 'TB' | 'BK' | 'SO';
type Doc = {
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

/** A line of a posted count (SO): system quantity at the count, counted and the difference applied (BR-16). */
type CountLine = {
    productId: number;
    name: string;
    code: string;
    photo: string | null;
    unit: string;
    systemMilli: number;
    countedMilli: number;
    deltaMilli: number | null;
};

type Props = { document: Doc; lines: Line[]; showCost: boolean; countLines: CountLine[] };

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
export default function StockDocument({ document: doc, lines, showCost, countLines }: Props) {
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
                    <Button asChild variant="outline">
                        <Link href={documentsIndex.url()} data-action="DOC-BACK">
                            <ArrowLeft aria-hidden />
                            Kembali
                        </Link>
                    </Button>
                }
            />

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
        </PageBody>
    );
}

/** The counted lines of an SO: what the system held when counted, what was counted and the difference. */
function CountLines({ rows }: { rows: CountLine[] }) {
    const tone = (delta: number) =>
        delta < 0 ? 'text-destructive' : delta > 0 ? 'text-success' : 'text-muted-foreground';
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
                { key: 'system', label: 'Sistem', align: 'right', cell: (l) => formatQtyUnit(l.systemMilli, l.unit) },
                { key: 'counted', label: 'Hitung', align: 'right', cell: (l) => formatQtyUnit(l.countedMilli, l.unit) },
                {
                    key: 'delta',
                    label: 'Beda',
                    align: 'right',
                    cell: (l) =>
                        l.deltaMilli === null ? (
                            '—'
                        ) : (
                            <span className={`font-medium ${tone(l.deltaMilli)}`}>{signedQty(l.deltaMilli)}</span>
                        ),
                },
            ]}
            phoneRow={(l) => ({
                leading: <ProductThumb key={l.photo ?? 'none'} src={l.photo} size={40} />,
                title: l.name,
                figure:
                    l.deltaMilli === null ? (
                        '—'
                    ) : (
                        <span className={`font-medium ${tone(l.deltaMilli)}`}>{signedQty(l.deltaMilli)}</span>
                    ),
                secondary: (
                    <>
                        Sistem {formatQtyUnit(l.systemMilli, l.unit)} · Hitung {formatQtyUnit(l.countedMilli, l.unit)}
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
