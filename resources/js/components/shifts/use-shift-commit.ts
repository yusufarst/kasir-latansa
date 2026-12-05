import { useState, useSyncExternalStore } from 'react';

import { type CommitOutcome, CommitSession } from '@/lib/commit';
import { requestJson } from '@/lib/http';
import { newUuid } from '@/lib/uuid';

/**
 * One idempotent shift command (C-11, C-13, C-14, C-15) on the CommitSession of COMMON-STANDARD §8:
 * one request in flight, the same client_uuid across retries and lost responses, a new one only after a
 * success or a rejection that needs a change. The shift commands have no status route: a request whose
 * answer was lost is simply sent again with the same key, and the server replays the recorded result.
 *
 * The URL may change between calls (the cash dialog serves one shift at a time); the key never does until
 * the outcome is definite.
 */
export function useShiftCommit<B extends Record<string, unknown>, R>(url: () => string) {
    const [session] = useState(
        () =>
            new CommitSession<B, R>({
                send: async (key, body, signal) => {
                    const { data } = await requestJson<R>('POST', url(), { client_uuid: key, ...body }, { signal });
                    return data;
                },
                status: async () => ({ recorded: false }),
                newUuid,
            }),
    );
    const state = useSyncExternalStore(session.subscribe.bind(session), () => session.state);

    return {
        state,
        busy: state !== 'idle',
        submit: (body: B): Promise<CommitOutcome<R>> => session.submit(body),
    };
}
