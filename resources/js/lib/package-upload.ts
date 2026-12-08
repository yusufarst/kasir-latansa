// BKP-UPLOAD (docs/09 §9 step 1): a package from a drive is sent to the server in resumable chunks and its
// SHA-256 is computed in the browser, to be matched by the server at completion. Plain functions over
// injected dependencies, so the order of the calls, the resume and the retries can be tested without a
// browser. The file is read one chunk at a time and never held in memory as a whole.

import { HttpError } from '@/lib/http';
import { Sha256 } from '@/lib/sha256';

export type UploadStatus = 'UPLOADING' | 'COMPLETE' | 'FAILED';

export type UploadState = {
    uuid: string;
    name: string;
    size: number;
    chunk_bytes: number;
    chunks_total: number;
    chunks_received: number;
    status: UploadStatus;
    expires_at: string;
    package: { key_id?: string; created_at?: string; kind?: string } | null;
};

/** The three server calls of an upload (admin.backup.uploads.store, .chunk, .complete). */
export type UploadApi = {
    start: (body: { client_uuid: string; name: string; size: number }) => Promise<UploadState>;
    chunk: (uuid: string, index: number, data: Uint8Array, signal?: AbortSignal) => Promise<UploadState>;
    complete: (uuid: string, sha256: string) => Promise<UploadState>;
};

/** Where the client_uuid of an unfinished upload is kept, so a reloaded page resumes the same upload. */
export type ResumeStore = {
    get: (key: string) => string | null;
    set: (key: string, value: string) => void;
    remove: (key: string) => void;
};

export type UploadProgress = { done: number; total: number };

export type UploadDeps = {
    api: UploadApi;
    store: ResumeStore;
    newUuid: () => string;
    /** Reads bytes [start, end) of the file; replaceable in tests. */
    read?: (file: Blob, start: number, end: number) => Promise<Uint8Array>;
    pause?: (ms: number) => Promise<void>;
    attempts?: number;
};

export const UPLOAD_EXTENSION = '.klb';

export const UPLOAD_MESSAGES = {
    extension: 'Pilih berkas backup dengan akhiran .klb.',
    empty: 'Berkas ini kosong.',
    tooBig: 'Berkas melebihi batas 20 GB.',
    cancelled: 'Pengiriman dibatalkan. Pilih berkas yang sama untuk melanjutkan.',
    lost: 'Koneksi terputus. Pilih berkas yang sama untuk melanjutkan.',
    desync: 'Unggahan tidak sinkron dengan server. Pilih berkas yang sama untuk mencoba lagi.',
} as const;

/** The client-side checks before anything is sent; the server checks the same again. */
export function validateFile(file: { name: string; size: number }, maxBytes: number): string | null {
    if (!file.name.toLowerCase().endsWith(UPLOAD_EXTENSION)) return UPLOAD_MESSAGES.extension;
    if (file.size <= 0) return UPLOAD_MESSAGES.empty;
    if (file.size > maxBytes) return UPLOAD_MESSAGES.tooBig;
    return null;
}

/** One file, one resumable upload: the same name, size and modification time resume the same upload. */
export const resumeKey = (file: { name: string; size: number; lastModified: number }): string =>
    `kasir.upload:${file.size}:${file.lastModified}:${file.name}`;

/** A lost connection or a server error is retried; a refusal (422, 409) is not. */
export const isTransient = (e: unknown): boolean => e instanceof HttpError && (e.status === 0 || e.status >= 500);

const defaultRead = async (file: Blob, start: number, end: number): Promise<Uint8Array> =>
    new Uint8Array(await file.slice(start, end).arrayBuffer());

const defaultPause = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms));

const aborted = () => new DOMException('Aborted', 'AbortError');

/**
 * Sends the file and returns the completed upload. The hash is computed over every chunk, including the ones
 * the server already has (they are read again, not resent), so a resumed upload ends with the same SHA-256
 * as an uninterrupted one. Throws an HttpError for a refusal, an AbortError when the signal aborts.
 */
export async function uploadPackage(
    file: File,
    deps: UploadDeps,
    options: { signal?: AbortSignal; onProgress?: (p: UploadProgress) => void } = {},
): Promise<UploadState> {
    const { api, store, newUuid } = deps;
    const read = deps.read ?? defaultRead;
    const pause = deps.pause ?? defaultPause;
    const attempts = deps.attempts ?? 3;
    const key = resumeKey(file);

    const begin = async (): Promise<UploadState> => {
        const saved = store.get(key);
        const body = (client_uuid: string) => ({ client_uuid, name: file.name, size: file.size });
        const fresh = async () => {
            const client_uuid = newUuid();
            store.set(key, client_uuid);
            return api.start(body(client_uuid));
        };
        if (saved === null) return fresh();
        try {
            const state = await api.start(body(saved));
            // Failed or expired on the server: that upload cannot continue, so start a new one.
            return state.status === 'FAILED' ? await fresh() : state;
        } catch (e) {
            if (e instanceof HttpError && (e.code === 'PACKAGE_INVALID' || e.code === 'IDEMPOTENCY_CONFLICT'))
                return fresh();
            throw e;
        }
    };

    let state = await begin();
    if (state.status === 'COMPLETE') {
        store.remove(key);
        return state;
    }

    const hash = new Sha256();
    for (let index = 0; index < state.chunks_total; index++) {
        if (options.signal?.aborted) throw aborted();
        const start = index * state.chunk_bytes;
        const end = Math.min(start + state.chunk_bytes, file.size);
        const bytes = await read(file, start, end);
        if (bytes.length !== end - start) throw new HttpError(0, null); // the file changed or became unreadable
        hash.update(bytes);

        if (index >= state.chunks_received) {
            for (let attempt = 1; ; attempt++) {
                try {
                    state = await api.chunk(state.uuid, index, bytes, options.signal);
                    break;
                } catch (e) {
                    if (attempt >= attempts || !isTransient(e) || options.signal?.aborted) throw e;
                    await pause(500 * attempt);
                }
            }
            if (state.chunks_received < index + 1) throw new HttpError(0, null);
        }
        options.onProgress?.({ done: end, total: file.size });
    }

    state = await api.complete(state.uuid, hash.hex());
    store.remove(key);
    return state;
}
