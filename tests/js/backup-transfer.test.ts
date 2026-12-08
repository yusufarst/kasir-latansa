// BKP-SAVE, BKP-CHECK and BKP-DOWNLOAD (docs/09 §7): what is recorded and in which order, and that a cancelled,
// interrupted, full-disk or altered copy is never reported as valid.
import { createHash, randomBytes } from 'node:crypto';
import { describe, expect, it } from 'vitest';

import {
    checkFile,
    type FileHandleLike,
    type LinkInfo,
    type Progress,
    type RecordBody,
    REASONS,
    saveToDrive,
    startDownload,
    type TransferApi,
} from '@/lib/backup-transfer';

const data = new Uint8Array(randomBytes(400_000));
const link: LinkInfo = {
    url: '/admin/backup/x/download?signature=s',
    file_name: 'kasir-latansa_ab12cd34_20261205-020000_daily.klb',
    size: data.length,
    sha256: createHash('sha256').update(data).digest('hex'),
    expires_at: '2026-12-05T02:10:00Z',
};

/** The server's side of the contract: FILE_VERIFIED is only written when the hash equals the package's. */
function fakeApi(over: { link?: () => Promise<LinkInfo> } = {}) {
    const calls: RecordBody[] = [];
    const api: TransferApi = {
        link: over.link ?? (async () => link),
        record: async (body) => {
            calls.push(body);
            const stage =
                body.stage === 'FILE_VERIFIED' && body.sha256 !== link.sha256 ? 'TRANSFER_FAILED' : body.stage;
            return { stage };
        },
    };
    return { api, calls, stages: () => calls.map((c) => c.stage) };
}

function fakeHandle(opts: { failAfter?: number; corrupt?: boolean } = {}) {
    const chunks: Uint8Array[] = [];
    let aborted = false;
    let closed = false;
    const handle: FileHandleLike = {
        createWritable: async () => ({
            write: async (chunk) => {
                if (opts.failAfter !== undefined && chunks.reduce((n, c) => n + c.length, 0) >= opts.failAfter) {
                    throw new DOMException('No space left', 'QuotaExceededError');
                }
                chunks.push(opts.corrupt && chunks.length === 0 ? chunk.map((b, i) => (i === 0 ? b ^ 1 : b)) : chunk);
            },
            close: async () => {
                closed = true;
            },
            abort: async () => {
                aborted = true;
            },
        }),
        getFile: async () => new File(chunks as BlobPart[], link.file_name),
    };
    return { handle, written: () => chunks, aborted: () => aborted, closed: () => closed };
}

/** The package as a response that arrives in 64 KB pieces, like a network stream. */
const respond =
    (body: Uint8Array, init: ResponseInit = {}) =>
    async () =>
        new Response(
            new ReadableStream<Uint8Array>({
                start(controller) {
                    for (let at = 0; at < body.length; at += 65_536) controller.enqueue(body.subarray(at, at + 65_536));
                    controller.close();
                },
            }),
            init,
        );

describe('saveToDrive (BKP-SAVE)', () => {
    it('records STARTED, streams the package, reads it back and records FILE_VERIFIED', async () => {
        const { api, calls, stages } = fakeApi();
        const file = fakeHandle();
        const progress: Progress[] = [];
        const outcome = await saveToDrive({
            api,
            picker: async (options) => {
                expect(options.suggestedName).toBe(link.file_name);
                return file.handle;
            },
            fetchPackage: respond(data),
            suggestedName: link.file_name,
            onProgress: (p) => progress.push(p),
        });

        expect(outcome).toEqual({ kind: 'verified' });
        expect(stages()).toEqual(['STARTED', 'FILE_VERIFIED']);
        expect(calls[0]).toMatchObject({ method: 'FSA' });
        expect(calls[1]).toEqual({ stage: 'FILE_VERIFIED', method: 'FSA', sha256: link.sha256 });
        expect(Buffer.concat(file.written())).toEqual(Buffer.from(data));
        expect(file.closed()).toBe(true);
        expect(progress.some((p) => p.phase === 'saving')).toBe(true);
        expect(progress.at(-1)).toMatchObject({ phase: 'checking', done: data.length, total: data.length });
    });

    it('takes the link only after the owner chose a file, and records a cancelled dialog as failed', async () => {
        let linked = false;
        const { api, calls } = fakeApi({
            link: async () => {
                linked = true;
                return link;
            },
        });
        const outcome = await saveToDrive({
            api,
            picker: async () => {
                throw new DOMException('The user aborted a request.', 'AbortError');
            },
            fetchPackage: respond(data),
            suggestedName: link.file_name,
        });

        expect(outcome).toEqual({ kind: 'cancelled' });
        expect(linked).toBe(false);
        expect(calls).toEqual([{ stage: 'TRANSFER_FAILED', method: 'FSA', reason: REASONS.cancelled }]);
    });

    it('stops on a full disk, aborts the file and never reports it valid', async () => {
        const { api, stages, calls } = fakeApi();
        const file = fakeHandle({ failAfter: 100_000 });
        const outcome = await saveToDrive({
            api,
            picker: async () => file.handle,
            fetchPackage: respond(data),
            suggestedName: link.file_name,
        });

        expect(outcome).toEqual({ kind: 'failed', reason: REASONS.diskFull });
        expect(stages()).toEqual(['STARTED', 'TRANSFER_FAILED']);
        expect(calls[1]).toMatchObject({ reason: REASONS.diskFull });
        expect(file.aborted()).toBe(true);
        expect(file.closed()).toBe(false);
    });

    it('treats a short download as an interruption, not a copy', async () => {
        const { api, stages } = fakeApi();
        const file = fakeHandle();
        const outcome = await saveToDrive({
            api,
            picker: async () => file.handle,
            fetchPackage: respond(data.subarray(0, 150_000)),
            suggestedName: link.file_name,
        });

        expect(outcome).toEqual({ kind: 'failed', reason: REASONS.interrupted });
        expect(stages()).toEqual(['STARTED', 'TRANSFER_FAILED']);
        expect(file.aborted()).toBe(true);
    });

    it('refuses a file that reads back different, even when every byte was written', async () => {
        const { api, stages } = fakeApi();
        const outcome = await saveToDrive({
            api,
            picker: async () => fakeHandle({ corrupt: true }).handle,
            fetchPackage: respond(data),
            suggestedName: link.file_name,
        });

        expect(outcome).toEqual({ kind: 'failed', reason: REASONS.mismatch });
        // The hash is still sent; the server turns a mismatch into TRANSFER_FAILED.
        expect(stages()).toEqual(['STARTED', 'FILE_VERIFIED']);
    });

    it('fails on a refused download (expired link, no session)', async () => {
        const { api, stages } = fakeApi();
        const outcome = await saveToDrive({
            api,
            picker: async () => fakeHandle().handle,
            fetchPackage: respond(new Uint8Array(0), { status: 403 }),
            suggestedName: link.file_name,
        });

        expect(outcome.kind).toBe('failed');
        expect(stages()).toEqual(['STARTED', 'TRANSFER_FAILED']);
    });

    it('records a link that cannot be had, with nothing started', async () => {
        const { api, stages } = fakeApi({
            link: async () => {
                throw new Error('404');
            },
        });
        const outcome = await saveToDrive({
            api,
            picker: async () => fakeHandle().handle,
            fetchPackage: respond(data),
            suggestedName: link.file_name,
        });

        expect(outcome).toEqual({ kind: 'failed', reason: REASONS.link });
        expect(stages()).toEqual(['TRANSFER_FAILED']);
    });
});

describe('checkFile (BKP-CHECK)', () => {
    const expected = { size: link.size, sha256: link.sha256 };

    it('records FILE_VERIFIED for the same file', async () => {
        const { api, calls } = fakeApi();
        const outcome = await checkFile({ api, file: new File([data as BlobPart], 'x.klb'), expected });
        expect(outcome).toEqual({ kind: 'verified' });
        expect(calls).toEqual([{ stage: 'FILE_VERIFIED', method: 'CHECK', sha256: link.sha256 }]);
    });

    it('does not accept a different file of the same size', async () => {
        const { api } = fakeApi();
        const other = Uint8Array.from(data);
        other[10] ^= 0xff;
        const outcome = await checkFile({ api, file: new File([other as BlobPart], 'x.klb'), expected });
        expect(outcome).toEqual({ kind: 'failed', reason: REASONS.mismatch });
    });

    it('rejects a file of another size without reading it', async () => {
        const { api, calls } = fakeApi();
        const outcome = await checkFile({ api, file: new File([data.subarray(1) as BlobPart], 'x.klb'), expected });
        expect(outcome).toEqual({ kind: 'failed', reason: REASONS.size });
        expect(calls).toEqual([{ stage: 'TRANSFER_FAILED', method: 'CHECK', reason: REASONS.size }]);
    });
});

describe('startDownload (BKP-DOWNLOAD)', () => {
    it('records STARTED before the browser starts the download', async () => {
        const { api, calls } = fakeApi();
        const order: string[] = [];
        await startDownload({
            api: { ...api, record: async (b) => (order.push(`record ${b.stage}`), api.record(b)) },
            trigger: (url, name) => order.push(`download ${url} ${name}`),
        });
        expect(order).toEqual(['record STARTED', `download ${link.url} ${link.file_name}`]);
        expect(calls[0]).toEqual({ stage: 'STARTED', method: 'DOWNLOAD' });
    });

    it('does not download when STARTED could not be recorded', async () => {
        let downloaded = false;
        await expect(
            startDownload({
                api: {
                    link: async () => link,
                    record: async () => {
                        throw new Error('offline');
                    },
                },
                trigger: () => (downloaded = true),
            }),
        ).rejects.toThrow('offline');
        expect(downloaded).toBe(false);
    });
});
