import { Head } from '@inertiajs/react';
import { CircleAlert, CircleCheck, Download, FileSpreadsheet, TriangleAlert } from 'lucide-react';
import { type FormEvent, useCallback, useRef, useState, useSyncExternalStore } from 'react';
import { toast } from 'sonner';

import { ActionBar } from '@/components/app/action-bar';
import { PageBody, PageHeader } from '@/components/app/page-header';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { type CommitState, CommitSession } from '@/lib/commit';
import { formatMoney, formatQtyUnit } from '@/lib/format';
import { requestJson } from '@/lib/http';
import {
    commitLabel,
    fileMessage,
    fileProblem,
    type ImportPreview,
    type ImportResult,
    type ImportRow,
    resultMessage,
    uploadPreview,
} from '@/lib/product-import';
import { cn } from '@/lib/utils';
import { preview as previewRoute, store as storeRoute, template as templateRoute } from '@/routes/products/import';

type Props = {
    limits: { bytes: number; rows: number };
    costing: boolean;
    canPrice: boolean;
    units: string[];
};

function useSessionState(session: CommitSession<Record<string, never>, ImportResult> | null): CommitState {
    return useSyncExternalStore(
        useCallback((onChange: () => void) => (session ? session.subscribe(onChange) : () => undefined), [session]),
        () => session?.state ?? 'idle',
    );
}

/** One import commit: the preview token is the idempotency key, kept across retries and lost responses (CS-04, CS-05). */
function commitSession(token: string): CommitSession<Record<string, never>, ImportResult> {
    const send = async (key: string, signal?: AbortSignal) => {
        const { data } = await requestJson<ImportResult>('POST', storeRoute.url(), { client_uuid: key }, { signal });
        return data;
    };
    return new CommitSession<Record<string, never>, ImportResult>({
        send: (key, _body, signal) => send(key, signal),
        // The commit has no status route: repeating it with the same key replays the recorded result (RC-01).
        status: async (key) => {
            try {
                return { recorded: true, result: await send(key) };
            } catch (e) {
                const status = (e as { status?: number }).status ?? 0;
                if (status >= 400 && status < 500) return { recorded: false };
                throw e;
            }
        },
        newUuid: () => token,
        // Up to 5,000 products with opening stock take longer than a sale; a timeout only asks the server what happened.
        timeoutMs: 120_000,
    });
}

function Status({ errors }: { errors: string[] }) {
    if (errors.length === 0) {
        return (
            <span className="inline-flex items-center gap-1 font-medium text-success">
                <CircleCheck className="size-4 shrink-0" aria-hidden />
                Siap
            </span>
        );
    }
    return (
        <ul className="grid gap-1 text-destructive">
            {errors.map((message) => (
                <li key={message} className="flex items-start gap-1 font-medium">
                    <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                    <span>{message}</span>
                </li>
            ))}
        </ul>
    );
}

function priceText(row: ImportRow): string {
    return row.price > 0 ? formatMoney(row.price) : 'Belum ada harga';
}

function stockText(row: ImportRow): string {
    return row.stock_milli > 0 ? formatQtyUnit(row.stock_milli, row.unit ?? '') : '—';
}

/** The preview rows: a table from 768 px, a list on phones; rows with errors come first. */
function PreviewRows({ rows }: { rows: ImportRow[] }) {
    return (
        <>
            <table className="hidden w-full border-collapse text-sm md:table" data-testid="import-rows">
                <caption className="sr-only">Pratinjau impor produk</caption>
                <thead>
                    <tr className="border-b text-left text-muted-foreground">
                        <th scope="col" className="w-16 py-2 pr-3 font-medium">
                            Baris
                        </th>
                        <th scope="col" className="py-2 pr-3 font-medium">
                            Produk
                        </th>
                        <th scope="col" className="py-2 pr-3 font-medium">
                            Kategori
                        </th>
                        <th scope="col" className="py-2 pr-3 text-right font-medium">
                            Harga jual
                        </th>
                        <th scope="col" className="py-2 pr-3 text-right font-medium">
                            Stok awal
                        </th>
                        <th scope="col" className="py-2 font-medium">
                            Status
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr
                            key={row.row}
                            className={cn('border-b align-top', row.errors.length > 0 && 'bg-destructive-tint')}
                        >
                            <td className="tabular py-2 pr-3">{row.row}</td>
                            <td className="py-2 pr-3">
                                <span className="font-medium">{row.name || '(tanpa nama)'}</span>
                                <span className="text-caption block text-muted-foreground">
                                    {row.code ?? 'Kode otomatis'}
                                </span>
                            </td>
                            <td className="py-2 pr-3">{row.category ?? '—'}</td>
                            <td className="tabular py-2 pr-3 text-right">{priceText(row)}</td>
                            <td className="tabular py-2 pr-3 text-right">{stockText(row)}</td>
                            <td className="py-2">
                                <Status errors={row.errors} />
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
            <ul className="grid gap-2 md:hidden" aria-label="Pratinjau impor produk">
                {rows.map((row) => (
                    <li
                        key={row.row}
                        className={cn(
                            'grid gap-1 rounded-lg border p-3 text-sm',
                            row.errors.length > 0 && 'border-destructive/40 bg-destructive-tint',
                        )}
                    >
                        <p className="font-medium">
                            <span className="tabular text-muted-foreground">Baris {row.row}</span> ·{' '}
                            {row.name || '(tanpa nama)'}
                        </p>
                        <p className="tabular text-caption text-muted-foreground">
                            {row.code ?? 'Kode otomatis'} · {row.category ?? 'Tanpa kategori'} · {priceText(row)} · Stok
                            awal {stockText(row)}
                        </p>
                        <Status errors={row.errors} />
                    </li>
                ))}
            </ul>
        </>
    );
}

/** SCR-IMPORT, Impor produk: template → file → Periksa file → preview with row errors → Impor n produk (CAP-12, D-07). */
export default function ProductImport({ limits, costing, canPrice, units }: Props) {
    const [file, setFile] = useState<File | null>(null);
    const [fileError, setFileError] = useState<string | null>(null);
    const [checking, setChecking] = useState(false);
    const [preview, setPreview] = useState<ImportPreview | null>(null);
    const [session, setSession] = useState<CommitSession<Record<string, never>, ImportResult> | null>(null);
    const [commitError, setCommitError] = useState<string | null>(null);
    const [unknown, setUnknown] = useState(false);
    const [done, setDone] = useState<ImportResult | null>(null);
    const inputRef = useRef<HTMLInputElement>(null);
    const sessionState = useSessionState(session);
    const inFlight = sessionState !== 'idle';

    const reset = () => {
        // IMP-RESET: back to the file picker; the old preview token is simply never used again.
        setPreview(null);
        setSession(null);
        setFile(null);
        setFileError(null);
        setCommitError(null);
        setUnknown(false);
        if (inputRef.current) inputRef.current.value = '';
        window.requestAnimationFrame(() => inputRef.current?.focus());
    };

    const choose = (picked: File | null) => {
        setFile(picked);
        setFileError(picked ? fileProblem(picked) : null);
        setPreview(null);
        setSession(null);
        setCommitError(null);
        setUnknown(false);
        setDone(null);
    };

    const check = async (e: FormEvent) => {
        e.preventDefault();
        if (!file || checking) return;
        const problem = fileProblem(file);
        if (problem) {
            setFileError(problem);
            return;
        }
        setChecking(true);
        setFileError(null);
        setDone(null);
        try {
            const result = await uploadPreview(previewRoute.url(), file);
            setPreview(result);
            setSession(result.token ? commitSession(result.token) : null);
        } catch (error) {
            setPreview(null);
            setFileError(fileMessage(error));
        } finally {
            setChecking(false);
        }
    };

    const handle = (outcome: Awaited<ReturnType<CommitSession<Record<string, never>, ImportResult>['submit']>>) => {
        if (outcome.kind === 'success') {
            setDone(outcome.result);
            setPreview(null);
            setSession(null);
            setFile(null);
            setUnknown(false);
            if (inputRef.current) inputRef.current.value = '';
            toast.success(resultMessage(outcome.result));
        } else if (outcome.kind === 'rejected') {
            setUnknown(false);
            setCommitError(fileMessage(outcome.error));
        } else if (outcome.kind === 'not-recorded') {
            setUnknown(false);
            setCommitError('Belum tercatat. Coba lagi.');
        } else if (outcome.kind === 'unknown') {
            setUnknown(true);
        }
    };

    const submit = async () => {
        if (!session || inFlight) return;
        setCommitError(null);
        handle(await session.submit({}));
    };

    const recheck = async () => {
        if (!session) return;
        handle(await session.check());
    };

    const blocked = preview !== null && preview.totals.invalid > 0;

    return (
        <div className="flex min-h-[calc(100dvh-3.5rem)] flex-col md:min-h-[calc(100dvh-1.25rem)]">
            <Head title="Impor produk" />
            <PageBody width="reading" className="w-full flex-1">
                <PageHeader
                    title="Impor produk"
                    context="Daftar produk dan stok awal dari Excel atau CSV"
                    actions={
                        <Button asChild variant="outline">
                            <a href={templateRoute.url()} download data-action="IMP-TEMPLATE">
                                <Download aria-hidden />
                                Unduh template
                            </a>
                        </Button>
                    }
                />

                <section className="grid gap-2 text-sm" aria-labelledby="import-howto">
                    <h2 id="import-howto" className="text-base font-semibold">
                        Siapkan file
                    </h2>
                    <p>
                        Isi file mengikuti template. Kolom wajib: <strong>Nama produk</strong> dan{' '}
                        <strong>Harga jual</strong> (boleh kosong, produk tanpa harga belum bisa dijual). Kolom lain:
                        Kode produk (kosong = dibuat otomatis), Barcode (beberapa barcode dipisah tanda |), Kategori
                        (dibuat bila belum ada), Satuan (kosong = pcs), Stok minimum, Stok awal, Harga beli
                        {costing ? ' (wajib bila Stok awal diisi)' : ''}.
                    </p>
                    <p className="text-muted-foreground">
                        Excel (.xlsx, sheet pertama) atau CSV UTF-8, maksimal 2 MB dan{' '}
                        {limits.rows.toLocaleString('id-ID')} baris. Tulis angka tanpa pemisah ribuan, dan format kolom
                        Barcode sebagai teks agar angka nol di depan tidak hilang. Satuan yang dikenal:{' '}
                        {units.join(', ')}.
                    </p>
                    {!canPrice && (
                        <p className="flex items-start gap-2 text-warning">
                            <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                            Anda tidak punya izin mengatur harga jual. Kosongkan kolom Harga jual.
                        </p>
                    )}
                </section>

                {done && (
                    <Alert
                        role="status"
                        className="mt-5 border-success/40 bg-success-tint text-foreground"
                        data-testid="import-done"
                    >
                        <CircleCheck aria-hidden className="text-success" />
                        <div className="col-start-2 grid gap-1 text-sm">
                            <p className="font-semibold">{resultMessage(done)}</p>
                            {done.categories > 0 && <p>{done.categories} kategori baru dibuat.</p>}
                            {done.document && <p>Stok awal tercatat di dokumen {done.document}.</p>}
                            {done.replayed && <p>Impor ini sudah tercatat sebelumnya; tidak ada yang digandakan.</p>}
                        </div>
                    </Alert>
                )}

                <form onSubmit={(e) => void check(e)} data-action="IMP-PREVIEW" className="mt-6 grid gap-3" noValidate>
                    <label htmlFor="import-file" className="text-sm font-medium">
                        File produk (.xlsx atau .csv)
                    </label>
                    <div className="flex flex-col gap-3 sm:flex-row sm:items-start">
                        <div className="grid min-w-0 flex-1 gap-1.5">
                            <input
                                ref={inputRef}
                                id="import-file"
                                type="file"
                                name="file"
                                accept=".xlsx,.csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv"
                                disabled={checking || inFlight}
                                aria-invalid={fileError ? true : undefined}
                                aria-describedby={fileError ? 'import-file-error' : undefined}
                                onChange={(e) => choose(e.target.files?.[0] ?? null)}
                                className="block h-11 w-full rounded-md border border-input bg-background px-2 text-base text-foreground file:mr-3 file:h-full file:cursor-pointer file:border-0 file:bg-transparent file:px-2 file:text-sm file:font-medium file:text-primary aria-invalid:border-destructive md:h-10"
                            />
                            {fileError && (
                                <p
                                    id="import-file-error"
                                    role="alert"
                                    className="flex items-start gap-1 text-sm font-medium text-destructive"
                                >
                                    <CircleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                                    {fileError}
                                </p>
                            )}
                        </div>
                        <Button
                            type="submit"
                            disabled={!file || fileError !== null || checking || inFlight}
                            className="w-full sm:w-auto"
                        >
                            {checking ? <Spinner /> : <FileSpreadsheet aria-hidden />}
                            {checking ? 'Memeriksa…' : 'Periksa file'}
                        </Button>
                    </div>
                </form>

                {preview && (
                    <section className="mt-8 grid gap-3" aria-labelledby="import-preview" data-testid="import-preview">
                        <h2 id="import-preview" className="text-base font-semibold">
                            Pratinjau
                        </h2>
                        <p className="tabular text-sm" aria-live="polite" data-testid="import-totals">
                            {preview.totals.rows} baris dibaca: {preview.totals.valid} siap
                            {preview.totals.invalid > 0 ? `, ${preview.totals.invalid} perlu diperbaiki` : ''}.
                            {!blocked && (
                                <>
                                    {' '}
                                    {preview.totals.categories} kategori baru, {preview.totals.stock_lines} produk
                                    dengan stok awal.
                                </>
                            )}
                        </p>
                        {preview.ignored.length > 0 && (
                            <p className="flex items-start gap-2 text-sm text-warning">
                                <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                                Kolom tidak dikenal dan diabaikan: {preview.ignored.join(', ')}.
                            </p>
                        )}
                        {blocked && (
                            <p className="text-sm text-muted-foreground">
                                Tidak ada yang disimpan. Perbaiki baris yang ditandai di file Anda, lalu pilih Ganti
                                file dan periksa lagi.
                            </p>
                        )}
                        <PreviewRows rows={preview.rows} />
                        {preview.hidden > 0 && (
                            <p className="text-caption text-muted-foreground">
                                Menampilkan {preview.rows.length} dari {preview.totals.rows} baris
                                {blocked ? '; baris bermasalah ditampilkan lebih dulu' : ''}.
                            </p>
                        )}
                    </section>
                )}

                {commitError && (
                    <Alert
                        variant="destructive"
                        className="mt-4 border-destructive/30 bg-destructive-tint text-destructive"
                        data-action="IMP-COMMIT"
                    >
                        <CircleAlert aria-hidden />
                        <div className="col-start-2 text-sm">{commitError}</div>
                    </Alert>
                )}
                {unknown && (
                    <Alert
                        role="alert"
                        className="mt-4 border-warning/40 bg-warning-tint text-warning"
                        data-action="IMP-COMMIT"
                    >
                        <TriangleAlert aria-hidden />
                        <div className="col-start-2 grid gap-2 text-sm font-medium">
                            <p>Koneksi terputus. Hasil impor belum diketahui, jangan tutup halaman ini.</p>
                            <div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => void recheck()}
                                    disabled={inFlight}
                                >
                                    Periksa lagi
                                </Button>
                            </div>
                        </div>
                    </Alert>
                )}
            </PageBody>

            {preview && (
                <ActionBar>
                    <div className="flex w-full flex-col gap-2 sm:flex-row sm:items-center sm:justify-end">
                        <Button
                            type="button"
                            variant="outline"
                            data-action="IMP-RESET"
                            disabled={inFlight}
                            onClick={reset}
                            className="w-full sm:w-auto"
                        >
                            Ganti file
                        </Button>
                        <Button
                            type="button"
                            size="lg"
                            data-action="IMP-COMMIT"
                            disabled={blocked || inFlight || session === null}
                            onClick={() => void submit()}
                            className="w-full sm:w-auto"
                        >
                            {inFlight && <Spinner />}
                            {inFlight ? 'Memproses…' : commitLabel(preview.totals)}
                        </Button>
                    </div>
                </ActionBar>
            )}
        </div>
    );
}

ProductImport.layout = { title: 'Impor produk', task: true };
