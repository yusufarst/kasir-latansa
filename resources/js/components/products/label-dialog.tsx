import { Printer } from 'lucide-react';
import { useState } from 'react';

import { Field } from '@/components/app/field';
import { ResponsiveDialog } from '@/components/app/responsive-dialog';
import { selectClass } from '@/components/stock/banner';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { loadDevice } from '@/lib/device';
import { HttpError, requestJson } from '@/lib/http';
import { LABEL_MAX_QTY, labelQtyError, type LabelSize } from '@/lib/labels';
import { printUrl } from '@/lib/print';
import { labels } from '@/routes/products';

type Props = { product: { id: number; code: string; barcodes: { id: number; code: string }[] } };

type Errors = Partial<Record<'qty' | 'size' | 'code' | 'form', string>>;

/** PROD-LABELS (CAP-16, docs/04 PR-07): Jumlah, Ukuran and Kode, checked by the server, then printed through the hidden iframe (PR-03). Nothing is saved. */
export function LabelDialog({ product }: Props) {
    const [open, setOpen] = useState(false);
    const [qty, setQty] = useState('1');
    const [size, setSize] = useState<LabelSize>('58');
    const [code, setCode] = useState(product.code);
    const [errors, setErrors] = useState<Errors>({});
    const [busy, setBusy] = useState(false);
    const [fallback, setFallback] = useState<string | null>(null);

    const count = /^\d+$/.test(qty.trim()) ? Number(qty.trim()) : 0;
    const query = () => ({ qty: String(count), size, code });
    const url = () => labels.url({ product: product.id }, { query: query() });

    const show = (next: boolean) => {
        if (next) {
            // The paper width of this device is the default size (PR-07).
            setSize(loadDevice().paperWidth === 80 ? '80' : '58');
            setQty('1');
            setCode(product.code);
            setErrors({});
            setFallback(null);
        }
        setOpen(next);
    };

    const print = async () => {
        if (busy) return;
        const qtyError = labelQtyError(qty);
        if (qtyError) {
            setErrors({ qty: qtyError });
            return;
        }
        setBusy(true);
        setErrors({});
        setFallback(null);
        try {
            // The server checks the query first, so a refusal shows here and not on paper.
            await requestJson('GET', url());
            const result = await printUrl(url());
            if (result === 'failed') {
                setFallback(url());
            } else {
                setOpen(false);
            }
        } catch (e) {
            if (e instanceof HttpError && e.status === 422 && e.body?.fields) {
                const fields = e.body.fields;
                const pick = (key: string) => {
                    const v = fields[key];
                    return Array.isArray(v) ? v[0] : v;
                };
                setErrors({ qty: pick('qty'), size: pick('size'), code: pick('code') });
            } else {
                setErrors({
                    form:
                        e instanceof HttpError && e.status === 0
                            ? 'Tidak bisa terhubung. Periksa koneksi, lalu coba lagi.'
                            : 'Label belum bisa dibuat. Coba lagi.',
                });
            }
        } finally {
            setBusy(false);
        }
    };

    return (
        <>
            <Button
                type="button"
                variant="outline"
                data-action="PROD-LABELS"
                onClick={() => show(true)}
                className="w-full sm:w-auto"
            >
                <Printer aria-hidden />
                Cetak label
            </Button>
            <ResponsiveDialog
                open={open}
                onOpenChange={show}
                busy={busy}
                title="Cetak label"
                description="Label memuat nama produk dan barcode. Harga tidak dicetak, jadi label tidak perlu diganti saat harga berubah."
                footer={
                    <Button
                        type="button"
                        data-action="PROD-LABELS"
                        disabled={busy}
                        onClick={() => void print()}
                        className="w-full sm:w-auto"
                    >
                        {busy ? <Spinner /> : <Printer aria-hidden />}
                        {busy
                            ? 'Memproses…'
                            : count >= 1 && count <= LABEL_MAX_QTY
                              ? `Cetak ${count} label`
                              : 'Cetak label'}
                    </Button>
                }
            >
                <div className="grid gap-4" data-action="PROD-LABELS">
                    <Field label="Jumlah" error={errors.qty} helper="1 sampai 200 label.">
                        <Input
                            inputMode="numeric"
                            autoComplete="off"
                            maxLength={3}
                            value={qty}
                            disabled={busy}
                            onChange={(e) => setQty(e.target.value.replace(/\D/g, ''))}
                            onKeyDown={(e) => e.key === 'Enter' && e.preventDefault()}
                        />
                    </Field>
                    <Field label="Ukuran" error={errors.size}>
                        <select
                            className={selectClass}
                            value={size}
                            disabled={busy}
                            onChange={(e) => setSize(e.target.value as LabelSize)}
                        >
                            <option value="58">58 mm (rol)</option>
                            <option value="80">80 mm (rol)</option>
                            <option value="a4">A4 (3 × 8 label per lembar)</option>
                        </select>
                    </Field>
                    <Field label="Kode" error={errors.code}>
                        <select
                            className={selectClass}
                            value={code}
                            disabled={busy}
                            onChange={(e) => setCode(e.target.value)}
                        >
                            <option value={product.code}>{product.code} (kode produk)</option>
                            {product.barcodes.map((b) => (
                                <option key={b.id} value={b.code}>
                                    {b.code} (barcode)
                                </option>
                            ))}
                        </select>
                    </Field>
                    {errors.form && (
                        <p role="alert" className="text-sm font-medium text-destructive">
                            {errors.form}
                        </p>
                    )}
                    {fallback && (
                        <p role="alert" className="text-sm text-destructive">
                            Label belum tercetak.{' '}
                            <a
                                href={fallback}
                                target="_blank"
                                rel="noreferrer"
                                className="inline-flex min-h-11 items-center font-medium underline underline-offset-4 md:min-h-0"
                            >
                                Buka label
                            </a>
                        </p>
                    )}
                </div>
            </ResponsiveDialog>
        </>
    );
}
