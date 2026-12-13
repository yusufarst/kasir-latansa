import { Printer } from 'lucide-react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { withPaperWidth } from '@/lib/device';
import { printUrl } from '@/lib/print';
import { print } from '@/routes/shifts';

/**
 * CLOSE-PRINT and SHIFT-PRINT: the recap (PR-06) prints through a hidden iframe. When the iframe cannot
 * print, the recap opens in a tab (PR-06).
 */
export function PrintRecap({
    shiftId,
    action,
    variant = 'default',
    className,
}: {
    shiftId: number;
    action: 'CLOSE-PRINT' | 'SHIFT-PRINT';
    variant?: 'default' | 'outline';
    className?: string;
}) {
    const [working, setWorking] = useState(false);
    const [failed, setFailed] = useState(false);
    const url = withPaperWidth(print.url({ shift: shiftId }));

    const run = async () => {
        if (working) return;
        setWorking(true);
        setFailed((await printUrl(url)) === 'failed');
        setWorking(false);
    };

    return (
        <>
            <Button
                type="button"
                variant={variant}
                size="lg"
                data-action={action}
                onClick={() => void run()}
                className={className}
            >
                {working ? <Spinner /> : <Printer aria-hidden />}
                Cetak rekap
            </Button>
            {failed && (
                <p role="alert" className="basis-full text-sm text-destructive">
                    Rekap belum tercetak.{' '}
                    <a
                        href={url}
                        target="_blank"
                        rel="noreferrer"
                        data-action={action}
                        className="inline-flex min-h-11 items-center font-medium underline underline-offset-4 md:min-h-0"
                    >
                        Buka rekap
                    </a>
                </p>
            )}
        </>
    );
}
