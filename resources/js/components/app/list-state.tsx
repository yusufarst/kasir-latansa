import { CircleAlert, Inbox, SearchX } from 'lucide-react';
import { type ReactNode, useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';

/**
 * List states of COMMON-STANDARD §5.4: loading (skeleton only after 300 ms), empty (one sentence and one
 * action), no match, filtered empty and failed.
 */
export function ListLoading({ rows = 5 }: { rows?: number }) {
    const [visible, setVisible] = useState(false);
    useEffect(() => {
        const t = window.setTimeout(() => setVisible(true), 300);
        return () => window.clearTimeout(t);
    }, []);
    if (!visible) return <div aria-busy="true" className="min-h-24" />;
    return (
        <div aria-busy="true" aria-label="Memuat" className="flex flex-col gap-2 py-2">
            {Array.from({ length: rows }, (_, i) => (
                <Skeleton key={i} className="h-10 w-full" />
            ))}
        </div>
    );
}

export function ListEmpty({ message, action }: { message: string; action?: ReactNode }) {
    return (
        <div className="flex flex-col items-center gap-3 px-4 py-12 text-center">
            <Inbox className="size-6 text-muted-foreground" aria-hidden />
            <p className="text-sm text-muted-foreground">{message}</p>
            {action}
        </div>
    );
}

export function ListNoMatch({
    query,
    onClear,
    filtered = false,
    action,
    extra,
}: {
    query?: string;
    onClear: () => void;
    filtered?: boolean;
    action: string;
    /** A second next step beside the clear button, e.g. Tambah produk. */
    extra?: ReactNode;
}) {
    return (
        <div className="flex flex-col items-center gap-3 px-4 py-12 text-center">
            <SearchX className="size-6 text-muted-foreground" aria-hidden />
            <p className="text-sm text-muted-foreground">
                {query ? `Tidak ada hasil untuk "${query}".` : 'Tidak ada data yang cocok dengan filter.'}
            </p>
            <div className="flex flex-wrap justify-center gap-2">
                <Button variant="outline" size="sm" data-action={action} onClick={onClear}>
                    {filtered ? 'Hapus filter' : 'Hapus pencarian'}
                </Button>
                {extra}
            </div>
        </div>
    );
}

export function ListFailed({
    onRetry,
    message = 'Data gagal dimuat.',
    action,
}: {
    onRetry: () => void;
    message?: string;
    action: string;
}) {
    return (
        <div role="alert" className="flex flex-col items-center gap-3 px-4 py-12 text-center">
            <CircleAlert className="size-6 text-destructive" aria-hidden />
            <p className="text-sm">{message}</p>
            <Button variant="outline" size="sm" data-action={action} onClick={onRetry}>
                Coba lagi
            </Button>
        </div>
    );
}
