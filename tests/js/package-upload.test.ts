// BKP-UPLOAD (docs/09 §9 step 1, FT-BACKUP-03 client side): the order of the calls, the resume, the retries and
// the SHA-256 that the server matches at completion.
import { createHash } from 'node:crypto';
import { describe, expect, it, vi } from 'vitest';

import { HttpError } from '@/lib/http';
import {
    isTransient,
    resumeKey,
    type ResumeStore,
    type UploadApi,
    type UploadState,
    uploadPackage,
    validateFile,
} from '@/lib/package-upload';

const CHUNK = 4;

function bytes(n: number): Uint8Array {
    return Uint8Array.from({ length: n }, (_, i) => (i * 7 + 3) % 251);
}

function fakeFile(data: Uint8Array, name = 'backup.klb') {
    return { name, size: data.length, lastModified: 1_700_000_000_000, data } as unknown as File;
}

const read = async (file: Blob, start: number, end: number) =>
    (file as unknown as { data: Uint8Array }).data.slice(start, end);

function memoryStore(): ResumeStore & { map: Map<string, string> } {
    const map = new Map<string, string>();
    return {
        map,
        get: (k) => map.get(k) ?? null,
        set: (k, v) => void map.set(k, v),
        remove: (k) => void map.delete(k),
    };
}

/** A server that keeps what it received, as the real one does. */
function fakeServer(size: number) {
    const received: Uint8Array[] = [];
    const calls: string[] = [];
    let status: UploadState['status'] = 'UPLOADING';
    let completeWith: string | null = null;
    const state = (): UploadState => ({
        uuid: 'u-1',
        name: 'backup.klb',
        size,
        chunk_bytes: CHUNK,
        chunks_total: Math.ceil(size / CHUNK),
        chunks_received: received.length,
        status,
        expires_at: '2026-12-09T00:00:00Z',
        package: status === 'COMPLETE' ? { key_id: 'abcd', kind: 'manual' } : null,
    });
    const api: UploadApi = {
        start: vi.fn(async () => (calls.push('start'), state())),
        chunk: vi.fn(async (_uuid, index, data) => {
            calls.push(`chunk${index}`);
            if (index === received.length) received.push(data);
            return state();
        }),
        complete: vi.fn(async (_uuid, sha) => {
            calls.push('complete');
            completeWith = sha;
            status = 'COMPLETE';
            return state();
        }),
    };
    return { api, received, calls, sha: () => completeWith, setStatus: (s: UploadState['status']) => (status = s) };
}

describe('validateFile', () => {
    it('accepts a .klb file within the limit, in any letter case', () => {
        expect(validateFile({ name: 'a.klb', size: 10 }, 100)).toBeNull();
        expect(validateFile({ name: 'A.KLB', size: 100 }, 100)).toBeNull();
    });

    it('refuses another extension, an empty file and a file over the limit', () => {
        expect(validateFile({ name: 'a.zip', size: 10 }, 100)).toBe('Pilih berkas backup dengan akhiran .klb.');
        expect(validateFile({ name: 'a.klb', size: 0 }, 100)).toBe('Berkas ini kosong.');
        expect(validateFile({ name: 'a.klb', size: 101 }, 100)).toBe('Berkas melebihi batas 20 GB.');
    });
});

describe('uploadPackage', () => {
    it('sends every chunk in order, then completes with the SHA-256 of the whole file', async () => {
        const data = bytes(10);
        const server = fakeServer(data.length);
        const store = memoryStore();
        const progress: number[] = [];

        const done = await uploadPackage(
            fakeFile(data),
            { api: server.api, store, newUuid: () => 'client-1', read },
            { onProgress: (p) => progress.push(p.done) },
        );

        expect(server.calls).toEqual(['start', 'chunk0', 'chunk1', 'chunk2', 'complete']);
        expect(server.sha()).toBe(createHash('sha256').update(data).digest('hex'));
        expect(Buffer.concat(server.received).equals(Buffer.from(data))).toBe(true);
        expect(progress).toEqual([4, 8, 10]);
        expect(done.status).toBe('COMPLETE');
        expect(store.map.size).toBe(0);
    });

    it('keeps the client_uuid while unfinished and resumes from what the server has, with the same hash', async () => {
        const data = bytes(10);
        const server = fakeServer(data.length);
        const store = memoryStore();
        let fail = true;
        const flaky: UploadApi = {
            ...server.api,
            chunk: vi.fn(async (uuid, index, d, signal) => {
                if (index === 2 && fail) throw new HttpError(422, { code: 'PACKAGE_INVALID', message: 'putus' });
                return server.api.chunk(uuid, index, d, signal);
            }),
        };
        await expect(
            uploadPackage(fakeFile(data), { api: flaky, store, newUuid: () => 'client-1', read }),
        ).rejects.toBeInstanceOf(HttpError);
        expect(store.get(resumeKey(fakeFile(data)))).toBe('client-1');

        fail = false;
        server.calls.length = 0;
        await uploadPackage(fakeFile(data), { api: flaky, store, newUuid: () => 'client-2', read });

        // The resumed upload does not resend chunks 0 and 1, and the hash still covers the whole file.
        expect(server.calls).toEqual(['start', 'chunk2', 'complete']);
        expect(server.api.start).toHaveBeenLastCalledWith({ client_uuid: 'client-1', name: 'backup.klb', size: 10 });
        expect(server.sha()).toBe(createHash('sha256').update(data).digest('hex'));
    });

    it('retries a lost connection with the same chunk and gives up after the attempts', async () => {
        const data = bytes(4);
        const server = fakeServer(data.length);
        let n = 0;
        const api: UploadApi = {
            ...server.api,
            chunk: vi.fn(async (uuid, index, d, signal) => {
                if (n++ < 2) throw new HttpError(0, null);
                return server.api.chunk(uuid, index, d, signal);
            }),
        };
        const pause = vi.fn(async () => undefined);
        await uploadPackage(fakeFile(data), { api, store: memoryStore(), newUuid: () => 'c', read, pause });
        expect(api.chunk).toHaveBeenCalledTimes(3);
        expect(pause).toHaveBeenCalledTimes(2);

        const dead: UploadApi = {
            ...fakeServer(data.length).api,
            chunk: vi.fn(async () => Promise.reject(new HttpError(503, null))),
        };
        await expect(
            uploadPackage(fakeFile(data), {
                api: dead,
                store: memoryStore(),
                newUuid: () => 'c',
                read,
                pause,
                attempts: 2,
            }),
        ).rejects.toBeInstanceOf(HttpError);
        expect(dead.chunk).toHaveBeenCalledTimes(2);
    });

    it('never retries a refusal', async () => {
        const data = bytes(4);
        const server = fakeServer(data.length);
        const api: UploadApi = {
            ...server.api,
            chunk: vi.fn(async () => Promise.reject(new HttpError(409, { code: 'DISK_LOW', message: 'penuh' }))),
        };
        await expect(
            uploadPackage(fakeFile(data), { api, store: memoryStore(), newUuid: () => 'c', read }),
        ).rejects.toMatchObject({ code: 'DISK_LOW' });
        expect(api.chunk).toHaveBeenCalledTimes(1);
        expect(server.api.complete).not.toHaveBeenCalled();
    });

    it('starts a new upload when the saved one failed or expired on the server', async () => {
        const data = bytes(4);
        const server = fakeServer(data.length);
        const store = memoryStore();
        store.set(resumeKey(fakeFile(data)), 'old');
        const starts: string[] = [];
        const api: UploadApi = {
            ...server.api,
            start: vi.fn(async (body) => {
                starts.push(body.client_uuid);
                if (body.client_uuid === 'old')
                    throw new HttpError(422, { code: 'PACKAGE_INVALID', message: 'kedaluwarsa' });
                return server.api.start(body);
            }),
        };
        await uploadPackage(fakeFile(data), { api, store, newUuid: () => 'fresh', read });
        expect(starts).toEqual(['old', 'fresh']);
    });

    it('returns at once when the server already has the completed package', async () => {
        const data = bytes(8);
        const server = fakeServer(data.length);
        server.setStatus('COMPLETE');
        const store = memoryStore();
        const done = await uploadPackage(fakeFile(data), { api: server.api, store, newUuid: () => 'c', read });
        expect(done.status).toBe('COMPLETE');
        expect(server.api.chunk).not.toHaveBeenCalled();
        expect(server.api.complete).not.toHaveBeenCalled();
    });

    it('stops when the signal aborts and leaves the resume key for the next try', async () => {
        const data = bytes(12);
        const server = fakeServer(data.length);
        const store = memoryStore();
        const controller = new AbortController();
        const api: UploadApi = {
            ...server.api,
            chunk: vi.fn(async (uuid, index, d, signal) => {
                const state = await server.api.chunk(uuid, index, d, signal);
                if (index === 0) controller.abort();
                return state;
            }),
        };
        await expect(
            uploadPackage(fakeFile(data), { api, store, newUuid: () => 'c', read }, { signal: controller.signal }),
        ).rejects.toMatchObject({ name: 'AbortError' });
        expect(api.chunk).toHaveBeenCalledTimes(1);
        expect(store.get(resumeKey(fakeFile(data)))).toBe('c');
    });

    it('treats a file that cannot be read in full as a lost connection, not as a smaller file', async () => {
        const data = bytes(8);
        const server = fakeServer(data.length);
        const short = async (_f: Blob, start: number, end: number) => bytes(Math.max(0, end - start - 1));
        await expect(
            uploadPackage(fakeFile(data), { api: server.api, store: memoryStore(), newUuid: () => 'c', read: short }),
        ).rejects.toBeInstanceOf(HttpError);
        expect(server.api.complete).not.toHaveBeenCalled();
    });
});

describe('isTransient', () => {
    it('is true for a lost connection and a server error only', () => {
        expect(isTransient(new HttpError(0, null))).toBe(true);
        expect(isTransient(new HttpError(500, null))).toBe(true);
        expect(isTransient(new HttpError(422, null))).toBe(false);
        expect(isTransient(new Error('x'))).toBe(false);
    });
});
