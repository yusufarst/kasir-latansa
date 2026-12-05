import { useState, useSyncExternalStore } from 'react';

import { type CommitOutcome, CommitSession, type StatusReply } from '@/lib/commit';
import { HttpError, requestJson } from '@/lib/http';
import { newUuid } from '@/lib/uuid';

/**
 * One idempotent stock command (C-06, C-08, C-09) on the CommitSession of COMMON-STANDARD §8: one request in
 * flight and the same client_uuid across retries and lost responses. These commits have no status route, so an
 * unknown outcome repeats the request with the same key and the server replays the recorded result (RC-01).
 */
export function useStockCommit<B extends Record<string, unknown>, R>(url: () => string) {
    const [session] = useState(() => {
        const memo: { body: B | null } = { body: null };
        const commit = new CommitSession<B, R>({
            send: async (key, body, signal) => {
                memo.body = body;
                const { data } = await requestJson<R>('POST', url(), { client_uuid: key, ...body }, { signal });
                return data;
            },
            status: async (key) => {
                if (memo.body === null) throw new Error('No body to repeat');
                try {
                    const { data } = await requestJson<R>('POST', url(), { client_uuid: key, ...memo.body });
                    return { recorded: true, result: data } as StatusReply<R>;
                } catch (e) {
                    if (e instanceof HttpError && e.status >= 400 && e.status < 500) return { recorded: false };
                    throw e;
                }
            },
            newUuid,
        });
        return commit;
    });
    const state = useSyncExternalStore(session.subscribe.bind(session), () => session.state);

    return {
        state,
        busy: state !== 'idle',
        submit: (body: B): Promise<CommitOutcome<R>> => session.submit(body),
        /** "Periksa lagi" after an unknown outcome (RC-01). */
        check: (): Promise<CommitOutcome<R>> => session.check(),
    };
}
