import { CircleCheck, Printer } from 'lucide-react';

import { Button } from '@/components/ui/button';
import { formatMoney } from '@/lib/format';

export type SaleResult = {
    number: string;
    grandTotal: number;
    cashTendered: number | null;
    changeAmount: number;
};

/**
 * W-04 "Transaksi selesai" (SCR-PRINT views are loaded from here): replaces the cart until the next action. A scan starts the next sale (IS-16).
 * Printing never creates a sale: it only loads the receipt view (RC-05).
 */
export function ResultPanel({
    result,
    autoPrint,
    canReprint,
    printFailed,
    receiptUrl,
    onPrint,
    onNewSale,
}: {
    result: SaleResult;
    autoPrint: boolean;
    canReprint: boolean;
    printFailed: boolean;
    receiptUrl: string;
    onPrint: (copy: boolean) => void;
    onNewSale: () => void;
}) {
    return (
        <section
            aria-labelledby="sale-done"
            data-result
            className="grid justify-items-center gap-3 px-4 py-8 text-center md:px-6"
        >
            <CircleCheck className="size-10 text-success" aria-hidden />
            <div>
                <h2 id="sale-done" className="text-title-section">
                    Transaksi selesai
                </h2>
                <p className="tabular mt-1 text-sm text-muted-foreground" data-testid="sale-number">
                    {result.number}
                </p>
            </div>
            <div role="status">
                <p className="text-sm text-muted-foreground">
                    {result.cashTendered !== null ? 'Kembalian' : 'Total dibayar'}
                </p>
                <p className="text-figure-xl tabular" data-testid="sale-change">
                    {formatMoney(result.cashTendered !== null ? result.changeAmount : result.grandTotal)}
                </p>
            </div>

            {printFailed ? (
                <p className="text-sm text-destructive">
                    Struk belum tercetak.{' '}
                    <a
                        href={receiptUrl}
                        target="_blank"
                        rel="noreferrer"
                        data-action="POS-PRINT"
                        className="inline-flex min-h-11 items-center font-medium underline underline-offset-4 md:min-h-0"
                    >
                        Buka struk
                    </a>
                </p>
            ) : autoPrint ? (
                <p className="text-sm text-muted-foreground">Struk dikirim ke printer.</p>
            ) : null}

            <div className="mt-1 grid w-full max-w-xs gap-2">
                {!autoPrint && (
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        data-action="POS-PRINT"
                        onClick={() => onPrint(false)}
                    >
                        <Printer aria-hidden />
                        Cetak struk
                    </Button>
                )}
                {canReprint && autoPrint && (
                    <Button
                        type="button"
                        variant="outline"
                        size="lg"
                        data-action="POS-REPRINT"
                        onClick={() => onPrint(true)}
                    >
                        <Printer aria-hidden />
                        Cetak ulang
                    </Button>
                )}
                <Button type="button" size="lg" data-action="POS-NEW-SALE" onClick={onNewSale}>
                    Transaksi baru
                </Button>
                <p className="text-caption text-muted-foreground">atau langsung scan barang berikutnya</p>
            </div>
        </section>
    );
}
