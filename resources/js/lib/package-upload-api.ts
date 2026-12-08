import { type ApiErrorBody, HttpError, requestJson } from '@/lib/http';
import type { ResumeStore, UploadApi, UploadState } from '@/lib/package-upload';
import { chunk as chunkRoute, complete as completeRoute, store as storeRoute } from '@/routes/admin/backup/uploads';

function xsrfToken(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

/** One chunk as a raw body (the JSON helper cannot send bytes). */
async function putChunk(url: string, data: Uint8Array, signal?: AbortSignal): Promise<UploadState> {
    let res: Response;
    try {
        res = await fetch(url, {
            method: 'PUT',
            credentials: 'same-origin',
            signal,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'Content-Type': 'application/octet-stream',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: data as BodyInit,
        });
    } catch (e) {
        if (e instanceof DOMException && e.name === 'AbortError') throw e;
        throw new HttpError(0, null);
    }
    const text = await res.text();
    let json: { upload?: UploadState; error?: ApiErrorBody } | null;
    try {
        json = text ? JSON.parse(text) : null;
    } catch {
        json = null;
    }
    if (!res.ok || !json?.upload) throw new HttpError(res.status, json?.error ?? null);
    return json.upload;
}

/** The three calls of BKP-UPLOAD against the real routes. */
export const browserUploadApi: UploadApi = {
    start: async (body) => (await requestJson<{ upload: UploadState }>('POST', storeRoute.url(), body)).data.upload,
    chunk: (uuid, index, data, signal) => putChunk(chunkRoute.url({ upload: uuid, index }), data, signal),
    complete: async (uuid, sha256) =>
        (await requestJson<{ upload: UploadState }>('POST', completeRoute.url({ upload: uuid }), { sha256 })).data
            .upload,
};

/** localStorage when the browser allows it, else memory: a private window still uploads, it just cannot resume after a reload. */
export function resumeStore(): ResumeStore {
    const memory = new Map<string, string>();
    const storage = (() => {
        try {
            const probe = '__kasir_probe__';
            window.localStorage.setItem(probe, '1');
            window.localStorage.removeItem(probe);
            return window.localStorage;
        } catch {
            return null;
        }
    })();
    return {
        get: (key) => (storage ? storage.getItem(key) : (memory.get(key) ?? null)),
        set: (key, value) => (storage ? storage.setItem(key, value) : void memory.set(key, value)),
        remove: (key) => (storage ? storage.removeItem(key) : void memory.delete(key)),
    };
}
