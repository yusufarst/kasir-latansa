import { useRef, useState } from 'react';
import { toast } from 'sonner';

import { Field, focusFirstError } from '@/components/app/field';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { useStockCommit } from '@/components/stock/use-stock-commit';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useOnline } from '@/hooks/use-online';
import type { CatalogProduct } from '@/lib/catalog';
import type { CommitOutcome } from '@/lib/commit';
import { formatQty, formatQtyUnit } from '@/lib/format';
import type { HttpError } from '@/lib/http';
import { deltaText, parseCounted } from '@/lib/quick-register';
import { cn } from '@/lib/utils';
import { store } from '@/routes/stock/corrections';

export type CorrectionReply = {
    document_id: number;
    number: string;
    product_id: number;
    produk: string;
    unit: string;
    system_qty_milli: number;
    counted_qty_milli: number;
    delta_qty_milli: number;
    replayed?: boolean;
};
type Body = { product_id: number; counted_qty_milli: number };

/**
 * POS-LINE-CORRECT (BR-16): the one-line stock correction of a Kasir line the outlet refuses for lack of stock. The
 * user types what is really in the shop (0 or more), reviews the change from the system quantity, and one commit
 * creates and posts the count document. Rendered only while open, so every attempt starts with a fresh client_uuid.
 */
export function StockCorrectDialog({
    product,
    onDone,
    onBack,
}: {
    product: CatalogProduct;
    onDone: (reply: CorrectionReply) => void;
    onBack: () => void;
}) {
    const online = useOnline();
    const commit = useStockCommit<Body, CorrectionReply>(() => store.url());
    const body = useRef<HTMLDivElement>(null);
    const [text, setText] = useState('');
    const [stage, setStage] = useState<'enter' | 'review'>('enter');
    const [error, setError] = useState<string | undefined>();
    const [notice, setNotice] = useState<{ tone: 'info' | 'error'; text: string } | null>(null);

    const busy = commit.busy;
    const working = commit.state === 'sending' || commit.state === 'checking';
    const counted = parseCounted(text, product.allowsDecimal);

    const review = () => {
        if (counted === null) {
            setError('Jumlah tidak valid.');
            focusFirstError(body.current);
            return;
        }
        setError(undefined);
        setNotice(null);
        setStage('review');
    };

    const finish = (out: CommitOutcome<CorrectionReply>) => {
        switch (out.kind) {
            case 'success':
                toast.success(`Stok ${out.result.produk} dikoreksi.`);
                onDone(out.result);
                return;
            case 'not-recorded':
                setNotice({
                    tone: 'info',
                    text: 'Belum tercatat. Pilih Koreksi stok lagi; data yang sama tidak akan tercatat dua kali.',
                });
                return;
            case 'rejected': {
                const e = out.error as HttpError;
                if (e.code === 'VALIDATION') {
                    const fields = e.body?.fields ?? {};
                    const first = (v: unknown) => String(Array.isArray(v) ? v[0] : v);
                    setError(fields.counted_qty_milli ? first(fields.counted_qty_milli) : undefined);
                    setNotice(fields.product_id ? { tone: 'error', text: first(fields.product_id) } : null);
                    setStage('enter');
                    focusFirstError(body.current);
                    return;
                }
                setNotice({ tone: 'error', text: e.message });
                return;
            }
            default:
                return;
        }
    };

    const confirm = async () => {
        if (busy || counted === null || !online) return;
        setNotice(null);
        finish(await commit.submit({ product_id: product.id, counted_qty_milli: counted }));
    };

    const footer =
        stage === 'enter' ? (
            <>
                <Button type="button" variant="outline" size="lg" data-action="POS-LINE-CORRECT" onClick={onBack}>
                    Kembali
                </Button>
                <Button
                    type="button"
                    size="lg"
                    data-action="POS-LINE-CORRECT"
                    disabled={text.trim() === ''}
                    onClick={review}
                    className="w-full md:w-auto"
                >
                    Tinjau koreksi
                </Button>
            </>
        ) : (
            <>
                <Button
                    type="button"
                    variant="outline"
                    size="lg"
                    data-action="POS-LINE-CORRECT"
                    disabled={busy}
                    onClick={() => setStage('enter')}
                >
                    Kembali
                </Button>
                <Button
                    type="button"
                    size="lg"
                    data-action="POS-LINE-CORRECT"
                    disabled={busy || !online}
                    onClick={() => void confirm()}
                    className="w-full md:w-auto"
                >
                    {working && <Spinner />}
                    {working ? 'Menyimpan…' : 'Koreksi stok'}
                </Button>
            </>
        );

    return (
        <ResponsiveDialog
            open
            onOpenChange={(next) => !next && !busy && onBack()}
            title="Koreksi stok"
            description={product.name}
            busy={busy}
            footer={footer}
        >
            <div ref={body} className="grid gap-4 pt-1">
                {commit.state === 'checking' && (
                    <p role="status" className="text-sm text-warning">
                        Koneksi terputus. Memeriksa apakah sudah tercatat…
                    </p>
                )}
                {commit.state === 'locked' && (
                    <div
                        role="alert"
                        className="grid gap-2 rounded-lg border border-warning/40 bg-warning-tint p-3 text-sm"
                    >
                        <span>Belum bisa memastikan koreksi tercatat. Layar dikunci supaya tidak dobel.</span>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-action="POS-LINE-CORRECT"
                            className="w-fit bg-background"
                            onClick={() => void commit.check().then(finish)}
                        >
                            Periksa lagi
                        </Button>
                    </div>
                )}
                {commit.state === 'idle' && notice && (
                    <p
                        role={notice.tone === 'error' ? 'alert' : 'status'}
                        className={cn(
                            'text-sm',
                            notice.tone === 'error' ? 'text-destructive' : 'text-muted-foreground',
                        )}
                    >
                        {notice.text}
                    </p>
                )}

                {stage === 'enter' ? (
                    <Field
                        label={`Jumlah di toko sekarang (${product.unit})`}
                        error={error}
                        helper={`Stok di sistem ${formatQtyUnit(product.stockMilli, product.unit)}. Hitung barang ini di rak dan yang dibawa pelanggan.`}
                    >
                        <Input
                            name="counted"
                            data-action="POS-LINE-CORRECT"
                            inputMode={product.allowsDecimal ? 'decimal' : 'numeric'}
                            autoComplete="off"
                            value={text}
                            onChange={(e) => {
                                setText(e.target.value);
                                setError(undefined);
                            }}
                            onFocus={(e) => e.target.select()}
                            autoFocus
                            onKeyDown={(e) => {
                                if (e.key !== 'Enter') return;
                                e.preventDefault();
                                if (text.trim() !== '') review();
                            }}
                        />
                    </Field>
                ) : (
                    <div
                        className="grid gap-2 rounded-lg border bg-muted/40 p-3 text-sm"
                        data-testid="correction-review"
                    >
                        <p className="font-medium">{product.name}</p>
                        <p className="tabular">
                            Stok sistem {formatQty(product.stockMilli)} menjadi{' '}
                            {formatQtyUnit(counted ?? 0, product.unit)} (
                            {deltaText((counted ?? 0) - product.stockMilli, product.unit)}).
                        </p>
                        <p className="text-caption text-muted-foreground">
                            Dicatat sebagai dokumen hitung stok dan bisa dilihat di Riwayat dokumen. Stok sistem saat
                            disimpan bisa berbeda bila ada penjualan lain; yang tercatat adalah jumlah yang Anda ketik.
                        </p>
                    </div>
                )}
            </div>
        </ResponsiveDialog>
    );
}
