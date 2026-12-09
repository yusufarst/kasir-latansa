import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';

import { PageBody, PageHeader } from '@/components/app/page-header';
import { AllDone, OpenShiftRows, QueueRow } from '@/components/reports/home-parts';
import { Panel, PanelNote } from '@/components/reports/panel';
import { SetupChecklist } from '@/components/reports/setup-checklist';
import { Button } from '@/components/ui/button';
import { formatDate, formatDateTimeCompact } from '@/lib/format';
import type { OperationalProps } from '@/lib/reports';
import { create as productsCreate } from '@/routes/products';
import { index as shiftsIndex } from '@/routes/shifts';
import { index as countsIndex } from '@/routes/stock/counts';
import { index as documentsIndex, show as documentShow } from '@/routes/stock/documents';
import { create as issueCreate } from '@/routes/stock/issue';
import { create as receiveCreate } from '@/routes/stock/receive';

const DOC_TYPE: Record<'TB' | 'BK' | 'SO', string> = { TB: 'Penerimaan', BK: 'Pengeluaran', SO: 'Hitung stok' };

/** W-12A: the operational Beranda of Admin Operasional. It leads with the day's work and shows no sales analytics. */
export function OperationalHome({ data }: { data: OperationalProps }) {
    const { queues, openShifts, documents, can, outlet } = data;
    const actions = [
        { show: can.receive, label: 'Terima barang', href: receiveCreate.url(), primary: true },
        { show: can.issue, label: 'Keluarkan barang', href: issueCreate.url(), primary: false },
        { show: can.count, label: 'Hitung stok', href: countsIndex.url(), primary: false },
        { show: can.products, label: 'Tambah produk', href: productsCreate.url(), primary: false },
    ].filter((a) => a.show);

    return (
        <PageBody width="full">
            <PageHeader title="Beranda" context={`${outlet.name} · Hari ini, ${formatDate(data.date)}`} />

            <SetupChecklist items={data.setup} />

            <div className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-12">
                <div className="md:col-span-2 lg:col-span-8">
                    <Panel
                        title="Pekerjaan hari ini"
                        badge={queues.length > 0 ? `${queues.length} hal` : undefined}
                        testId="queues"
                    >
                        {queues.length === 0 ? (
                            <AllDone>Semua pekerjaan hari ini beres.</AllDone>
                        ) : (
                            <ul className="divide-y lg:grid lg:grid-cols-2 lg:gap-3 lg:divide-y-0 lg:p-3 xl:grid-cols-3">
                                {queues.map((q) => (
                                    <QueueRow key={`${q.id}-${q.outlet ?? ''}`} queue={q} tile />
                                ))}
                            </ul>
                        )}
                    </Panel>
                </div>

                {actions.length > 0 && (
                    <div className="md:col-span-2 lg:col-span-4">
                        <Panel title="Tindakan cepat" testId="quick-actions">
                            <div className="grid grid-cols-2 gap-2 px-4 py-2 lg:grid-cols-1">
                                {actions.map((a) => (
                                    <Button
                                        key={a.label}
                                        asChild
                                        variant={a.primary ? 'default' : 'outline'}
                                        size="lg"
                                        className="w-full"
                                    >
                                        <Link href={a.href} data-action="HOME-OPS-ACTION">
                                            {a.label}
                                        </Link>
                                    </Button>
                                ))}
                            </div>
                        </Panel>
                    </div>
                )}

                {can.shifts && (
                    <div className="md:col-span-1 lg:col-span-6">
                        <Panel
                            title="Shift berjalan"
                            testId="shifts"
                            more={{ href: shiftsIndex.url(), label: 'Shift', action: 'HOME-SHIFT-MORE' }}
                        >
                            <OpenShiftRows shifts={openShifts} linked />
                        </Panel>
                    </div>
                )}

                {can.stock && (
                    <div className="md:col-span-1 lg:col-span-6">
                        <Panel
                            title="Dokumen stok terakhir"
                            testId="documents"
                            more={{ href: documentsIndex.url(), label: 'Riwayat dokumen', action: 'HOME-OPS-DOCS' }}
                        >
                            {documents.length === 0 ? (
                                <PanelNote>Belum ada dokumen stok.</PanelNote>
                            ) : (
                                <ul className="divide-y">
                                    {documents.map((d) => (
                                        <li key={d.number} data-testid="document-row">
                                            <Link
                                                href={documentShow.url({ number: d.number })}
                                                data-action="HOME-OPS-DOCS"
                                                className="flex min-h-14 items-center gap-3 px-4 py-2 [@media(hover:hover)]:hover:bg-accent/60"
                                            >
                                                <span className="min-w-0 flex-1">
                                                    <span className="tabular block truncate font-medium">
                                                        {d.number}
                                                    </span>
                                                    <span className="block truncate text-sm text-muted-foreground">
                                                        {DOC_TYPE[d.type]}
                                                        {d.supplier ? ` · ${d.supplier}` : ''} ·{' '}
                                                        {formatDateTimeCompact(d.at)}
                                                    </span>
                                                </span>
                                                <ChevronRight
                                                    className="size-4 shrink-0 text-muted-foreground"
                                                    aria-hidden
                                                />
                                            </Link>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Panel>
                    </div>
                )}
            </div>
        </PageBody>
    );
}
