// UT-COMMIT-01 (docs/06 §3): CommitSession states: a single request in flight, the uuid kept until a
// definitive answer, the 20 s give-up followed by a status check, and a new uuid only after a success or a
// rejection that requires changes (CS-03…CS-05, RC-01).
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { COMMIT_TIMEOUT_MS, CommitSession, type CommitError, type StatusReply } from '@/lib/commit';

type Result = { number: string };
type Body = { n: number };

const err = (status: number, code: string): CommitError => ({ status, code });

function setup(
    opts: {
        send?: (uuid: string, body: Body, signal: AbortSignal) => Promise<Result>;
        status?: (uuid: string) => Promise<StatusReply<Result>>;
    } = {},
) {
    let counter = 0;
    const sent: string[] = [];
    const persisted: (string | null)[] = [];
    const send = vi.fn(async (uuid: string, body: Body, signal: AbortSignal) => {
        sent.push(uuid);
        return opts.send ? opts.send(uuid, body, signal) : { number: 'N-1' };
    });
    const status = vi.fn(opts.status ?? (async () => ({ recorded: false }) as StatusReply<Result>));
    const session = new CommitSession<Body, Result>({
        send,
        status,
        newUuid: () => `uuid-${++counter}`,
        onUuid: (u) => persisted.push(u),
    });
    return { session, send, status, sent, persisted };
}

beforeEach(() => vi.useFakeTimers());
afterEach(() => vi.useRealTimers());

describe('UT-COMMIT-01 useCommit states', () => {
    it('sends once and clears the uuid after a success', async () => {
        const { session, sent, persisted } = setup();
        expect(session.state).toBe('idle');
        const out = await session.submit({ n: 1 });
        expect(out).toEqual({ kind: 'success', result: { number: 'N-1' } });
        expect(sent).toEqual(['uuid-1']);
        expect(session.uuid).toBeNull();
        expect(persisted).toEqual(['uuid-1', null]);
        expect(session.state).toBe('idle');
        // The next sale gets a new key.
        await session.submit({ n: 2 });
        expect(sent).toEqual(['uuid-1', 'uuid-2']);
    });

    it('allows a single request in flight and ignores repeat activations (CS-03)', async () => {
        let release!: (r: Result) => void;
        const { session, send } = setup({ send: () => new Promise<Result>((r) => (release = r)) });
        const first = session.submit({ n: 1 });
        expect(session.state).toBe('sending');
        expect(session.busy).toBe(true);
        expect(await session.submit({ n: 1 })).toEqual({ kind: 'ignored' });
        expect(await session.submit({ n: 1 })).toEqual({ kind: 'ignored' });
        expect(send).toHaveBeenCalledTimes(1);
        release({ number: 'N-9' });
        expect(await first).toEqual({ kind: 'success', result: { number: 'N-9' } });
    });

    it.each([
        'PRICE_CHANGED',
        'INSUFFICIENT_STOCK',
        'PRODUCT_NOT_SELLABLE',
        'VALIDATION',
        'IDEMPOTENCY_CONFLICT',
        'SHIFT_NOT_OPEN',
        'SHIFT_COUNTED',
    ])('renews the uuid after the rejection %s', async (code) => {
        const { session, sent } = setup({
            send: async () => Promise.reject(err(code === 'VALIDATION' ? 422 : 409, code)),
        });
        const out = await session.submit({ n: 1 });
        expect(out).toMatchObject({ kind: 'rejected', renewed: true });
        expect(session.uuid).toBeNull();
        await session.submit({ n: 1 });
        expect(sent).toEqual(['uuid-1', 'uuid-2']);
    });

    it('keeps the uuid after a rejection that needs no change (session expired)', async () => {
        const { session, sent } = setup({ send: async () => Promise.reject(err(419, 'SESSION_EXPIRED')) });
        expect(await session.submit({ n: 1 })).toMatchObject({ kind: 'rejected', renewed: false });
        await session.submit({ n: 1 });
        expect(sent).toEqual(['uuid-1', 'uuid-1']);
    });

    it('checks the status after a network error: recorded is a normal success', async () => {
        const { session, status } = setup({
            send: async () => Promise.reject(err(0, 'NETWORK')),
            status: async () => ({ recorded: true, result: { number: 'N-7' } }),
        });
        const out = await session.submit({ n: 1 });
        expect(out).toEqual({ kind: 'success', result: { number: 'N-7' } });
        expect(status).toHaveBeenCalledWith('uuid-1');
        expect(session.uuid).toBeNull();
        expect(session.state).toBe('idle');
    });

    it('keeps the SAME uuid when the status says not recorded, and resubmits with it', async () => {
        let attempt = 0;
        const { session, sent } = setup({
            send: async () => {
                if (++attempt === 1) throw err(0, 'NETWORK');
                return { number: 'N-2' };
            },
        });
        expect(await session.submit({ n: 1 })).toEqual({ kind: 'not-recorded' });
        expect(session.uuid).toBe('uuid-1');
        expect(session.state).toBe('idle');
        expect(await session.submit({ n: 1 })).toEqual({ kind: 'success', result: { number: 'N-2' } });
        expect(sent).toEqual(['uuid-1', 'uuid-1']);
    });

    it('treats 5xx and 503 BUSY as an unknown outcome', async () => {
        for (const [status, code] of [
            [500, 'SERVER_ERROR'],
            [503, 'BUSY'],
        ] as const) {
            const { session, status: check } = setup({ send: async () => Promise.reject(err(status, code)) });
            expect(await session.submit({ n: 1 })).toEqual({ kind: 'not-recorded' });
            expect(check).toHaveBeenCalledTimes(1);
            expect(session.uuid).toBe('uuid-1');
        }
    });

    it('gives up after 20 s, aborts the request and asks the server', async () => {
        let aborted = false;
        const { session, status } = setup({
            send: (_u, _b, signal) =>
                new Promise<Result>(() => {
                    signal.addEventListener('abort', () => (aborted = true));
                }),
            status: async () => ({ recorded: true, result: { number: 'N-3' } }),
        });
        const pending = session.submit({ n: 1 });
        await vi.advanceTimersByTimeAsync(COMMIT_TIMEOUT_MS - 1);
        expect(session.state).toBe('sending');
        expect(status).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(1);
        expect(await pending).toEqual({ kind: 'success', result: { number: 'N-3' } });
        expect(aborted).toBe(true);
        expect(status).toHaveBeenCalledWith('uuid-1');
    });

    it('stays locked while the status is unreachable and unlocks on "Periksa lagi"', async () => {
        let reachable = false;
        const { session, send } = setup({
            send: async () => Promise.reject(err(0, 'NETWORK')),
            status: async () => {
                if (!reachable) throw err(0, 'NETWORK');
                return { recorded: true, result: { number: 'N-4' } };
            },
        });
        expect(await session.submit({ n: 1 })).toEqual({ kind: 'unknown' });
        expect(session.state).toBe('locked');
        expect(session.busy).toBe(true);
        expect(await session.submit({ n: 1 })).toEqual({ kind: 'ignored' });
        expect(send).toHaveBeenCalledTimes(1);

        expect(await session.check()).toEqual({ kind: 'unknown' });
        reachable = true;
        expect(await session.check()).toEqual({ kind: 'success', result: { number: 'N-4' } });
        expect(session.state).toBe('idle');
        expect(session.uuid).toBeNull();
    });

    it('re-checks a restored pending uuid on load (RC-04) and ignores a check without one', async () => {
        const status = vi.fn(async () => ({ recorded: true, result: { number: 'N-5' } }) as StatusReply<Result>);
        const restored = new CommitSession<Body, Result>(
            { send: vi.fn(), status, newUuid: () => 'new' },
            'restored-uuid',
        );
        expect(await restored.check()).toEqual({ kind: 'success', result: { number: 'N-5' } });
        expect(status).toHaveBeenCalledWith('restored-uuid');
        expect(await restored.check()).toEqual({ kind: 'ignored' });
    });

    it('notifies subscribers of every state change', async () => {
        const { session } = setup();
        const seen: string[] = [];
        session.subscribe(() => seen.push(session.state));
        await session.submit({ n: 1 });
        expect(seen).toEqual(['sending', 'idle']);
    });
});
