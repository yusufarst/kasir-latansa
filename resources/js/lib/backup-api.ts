import { HttpError, requestJson } from '@/lib/http';
import type { LinkInfo, RecordBody, TransferApi } from '@/lib/backup-transfer';
import { link as linkRoute } from '@/routes/admin/backup';
import { store as transfersStore } from '@/routes/admin/backup/transfers';
import { newUuid } from '@/lib/uuid';

const ATTEMPTS = 3;

/** A lost connection or a server error is retried with the same client_uuid: the server records a stage once. */
const transient = (e: unknown): boolean => e instanceof HttpError && (e.status === 0 || e.status >= 500);

const pause = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms));

/** The two calls of a transfer for one package (admin.backup.link, admin.backup.transfers.store). */
export function transferApi(runUuid: string): TransferApi {
    return {
        link: async () => (await requestJson<LinkInfo>('POST', linkRoute.url({ run: runUuid }), {})).data,
        record: async (body: RecordBody) => {
            const client_uuid = newUuid();
            for (let attempt = 1; ; attempt++) {
                try {
                    const { data } = await requestJson<{ stage: RecordBody['stage'] }>(
                        'POST',
                        transfersStore.url({ run: runUuid }),
                        { ...body, client_uuid },
                    );
                    return data;
                } catch (e) {
                    if (attempt >= ATTEMPTS || !transient(e)) throw e;
                    await pause(400 * attempt);
                }
            }
        },
    };
}

/** The package request of the streamed save: the session cookie goes with the signed URL. */
export const fetchPackage = (url: string, signal: AbortSignal): Promise<Response> =>
    fetch(url, { credentials: 'same-origin', signal });

/** The browser's own download of a signed URL: it streams to disk and never loads the package into the page. */
export function triggerDownload(url: string, fileName: string): void {
    const a = document.createElement('a');
    a.href = url;
    a.download = fileName;
    a.rel = 'noopener';
    document.body.appendChild(a);
    a.click();
    a.remove();
}
