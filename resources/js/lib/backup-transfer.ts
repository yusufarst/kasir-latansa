// External backup copies from the browser (docs/09 §7): the stages of BKP-SAVE, BKP-DOWNLOAD and BKP-CHECK as
// plain functions over injected dependencies, so the order of the steps, what is recorded and what is never
// called valid can be tested without a browser. The package is streamed to the file and never held in memory.

import { sha256OfStream } from '@/lib/sha256';

export type LinkInfo = { url: string; file_name: string; size: number; sha256: string; expires_at: string };

export type RecordBody = {
    stage: 'STARTED' | 'FILE_VERIFIED' | 'TRANSFER_FAILED' | 'EXTERNAL_CONFIRMED';
    method?: 'FSA' | 'DOWNLOAD' | 'CHECK';
    sha256?: string;
    reason?: string;
    drive_label?: string;
};

/** The two server calls of a transfer; `record` answers with the stage the server actually wrote. */
export type TransferApi = {
    link: () => Promise<LinkInfo>;
    record: (body: RecordBody) => Promise<{ stage: RecordBody['stage'] }>;
};

export type Progress = { phase: 'saving' | 'checking'; done: number; total: number };

/** The slice of the File System Access API that is used (lib.dom does not declare it). */
export type WritableLike = {
    write: (chunk: Uint8Array) => Promise<void>;
    close: () => Promise<void>;
    abort: () => Promise<void>;
};
export type FileHandleLike = {
    createWritable: () => Promise<WritableLike>;
    getFile: () => Promise<File>;
};
export type SavePicker = (options: {
    suggestedName: string;
    types: { description: string; accept: Record<string, string[]> }[];
}) => Promise<FileHandleLike>;

export type CopyOutcome =
    /** FILE_VERIFIED was recorded: the file matches the package. */
    | { kind: 'verified' }
    /** TRANSFER_FAILED was recorded. */
    | { kind: 'failed'; reason: string }
    /** The owner closed the save dialog; TRANSFER_FAILED was recorded. */
    | { kind: 'cancelled' };

export const REASONS = {
    cancelled: 'Penyimpanan dibatalkan.',
    picker: 'Dialog simpan tidak bisa dibuka.',
    link: 'Berkas backup tidak bisa diambil dari server.',
    interrupted: 'Penyimpanan terputus sebelum selesai.',
    diskFull: 'Drive penuh.',
    size: 'Ukuran berkas tidak sama dengan backup.',
    mismatch: 'SHA-256 berkas tidak sama dengan backup.',
} as const;

export const isAbort = (e: unknown): boolean => e instanceof DOMException && e.name === 'AbortError';

export function writeFailureReason(e: unknown): string {
    if (e instanceof DOMException && (e.name === 'QuotaExceededError' || /full|space/i.test(e.message))) {
        return REASONS.diskFull;
    }
    return REASONS.interrupted;
}

/** Records a failed transfer and returns it as the outcome. */
async function fail(api: TransferApi, method: 'FSA' | 'CHECK', reason: string): Promise<CopyOutcome> {
    await api.record({ stage: 'TRANSFER_FAILED', method, reason });
    return { kind: 'failed', reason };
}

/** Reads a file back in chunks, hashes it, and records FILE_VERIFIED or TRANSFER_FAILED (the server decides). */
async function verifyFile(
    api: TransferApi,
    method: 'FSA' | 'CHECK',
    file: File,
    expected: { size: number; sha256: string },
    onProgress?: (p: Progress) => void,
    signal?: AbortSignal,
): Promise<CopyOutcome> {
    if (file.size !== expected.size) return fail(api, method, REASONS.size);
    const total = file.size;
    const { hex } = await sha256OfStream(
        file.stream() as ReadableStream<Uint8Array>,
        (done) => onProgress?.({ phase: 'checking', done, total }),
        signal,
    );
    const recorded = await api.record({ stage: 'FILE_VERIFIED', method, sha256: hex });
    return recorded.stage === 'FILE_VERIFIED' && hex === expected.sha256
        ? { kind: 'verified' }
        : { kind: 'failed', reason: REASONS.mismatch };
}

/**
 * BKP-SAVE: the save dialog first (it needs the click), then the signed link, STARTED, the streamed write, and the
 * read-back hash. Whatever goes wrong after the file was chosen is recorded as TRANSFER_FAILED; a partial file
 * is never reported as valid.
 */
export async function saveToDrive(deps: {
    api: TransferApi;
    picker: SavePicker;
    fetchPackage: (url: string, signal: AbortSignal) => Promise<Response>;
    suggestedName: string;
    onProgress?: (p: Progress) => void;
    signal?: AbortSignal;
}): Promise<CopyOutcome> {
    const { api, picker, onProgress } = deps;
    const signal = deps.signal ?? new AbortController().signal;

    let handle: FileHandleLike;
    try {
        handle = await picker({
            suggestedName: deps.suggestedName,
            types: [{ description: 'Backup Kasir Latansa', accept: { 'application/octet-stream': ['.klb'] } }],
        });
    } catch (e) {
        if (isAbort(e)) {
            await api.record({ stage: 'TRANSFER_FAILED', method: 'FSA', reason: REASONS.cancelled });
            return { kind: 'cancelled' };
        }
        return fail(api, 'FSA', REASONS.picker);
    }

    let link: LinkInfo;
    try {
        link = await api.link();
    } catch {
        return fail(api, 'FSA', REASONS.link);
    }
    await api.record({ stage: 'STARTED', method: 'FSA' });

    let writable: WritableLike | null = null;
    try {
        const response = await deps.fetchPackage(link.url, signal);
        if (!response.ok || response.body === null) throw new Error(`HTTP ${response.status}`);
        writable = await handle.createWritable();
        const reader = response.body.getReader();
        let written = 0;
        for (;;) {
            const { done, value } = await reader.read();
            if (done) break;
            await writable.write(value);
            written += value.length;
            onProgress?.({ phase: 'saving', done: written, total: link.size });
        }
        if (written !== link.size) throw new Error('Short read');
        await writable.close();
        writable = null;
    } catch (e) {
        await writable?.abort().catch(() => undefined);
        return fail(api, 'FSA', writeFailureReason(e));
    }

    try {
        const file = await handle.getFile();
        return await verifyFile(api, 'FSA', file, link, onProgress, signal);
    } catch {
        return fail(api, 'FSA', REASONS.interrupted);
    }
}

/** BKP-CHECK: hashes a file the owner picked from the drive and compares it with the package. */
export async function checkFile(deps: {
    api: TransferApi;
    file: File;
    expected: { size: number; sha256: string };
    onProgress?: (p: Progress) => void;
    signal?: AbortSignal;
}): Promise<CopyOutcome> {
    try {
        return await verifyFile(deps.api, 'CHECK', deps.file, deps.expected, deps.onProgress, deps.signal);
    } catch {
        return fail(deps.api, 'CHECK', REASONS.interrupted);
    }
}

/** BKP-DOWNLOAD: the signed link, STARTED, then the browser's own download (which streams to disk). */
export async function startDownload(deps: {
    api: TransferApi;
    trigger: (url: string, fileName: string) => void;
}): Promise<void> {
    const link = await deps.api.link();
    await deps.api.record({ stage: 'STARTED', method: 'DOWNLOAD' });
    deps.trigger(link.url, link.file_name);
}

/** The browser's save dialog, when it has one (Chrome and Edge on a computer). */
export function findSavePicker(
    scope: Partial<{ showSaveFilePicker: SavePicker }> = window as never,
): SavePicker | null {
    return typeof scope.showSaveFilePicker === 'function' ? scope.showSaveFilePicker.bind(scope) : null;
}
