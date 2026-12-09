// RC-09 / POS-TAKEOVER: one active Kasir tab per user and outlet; a second tab is blocked until it takes over.
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import { type ChannelLike, HELLO_WAIT_MS, RELEASE_WAIT_MS, TabCoordinator, tabKey } from '@/lib/tab-takeover';

type Handler = Parameters<ChannelLike['listen']>[0];

/** An in-memory BroadcastChannel: a message reaches every other member, never the sender. */
function bus() {
    const members: { handler: Handler | null }[] = [];
    return () => {
        const me: { handler: Handler | null } = { handler: null };
        members.push(me);
        const channel: ChannelLike = {
            post: (m) => members.filter((x) => x !== me).forEach((x) => x.handler?.(m)),
            listen: (h) => {
                me.handler = h;
            },
            close: () => {
                me.handler = null;
            },
        };
        return channel;
    };
}

function memory() {
    const data = new Map<string, string>();
    return {
        getItem: (k: string) => data.get(k) ?? null,
        setItem: (k: string, v: string) => void data.set(k, v),
        removeItem: (k: string) => void data.delete(k),
    };
}

const KEY = tabKey(7, 1);

function setup() {
    const open = bus();
    const storage = memory();
    let clock = 1_000;
    const tab = (id: string) => new TabCoordinator(KEY, id, open, storage, () => clock++);
    return { tab, storage };
}

beforeEach(() => vi.useFakeTimers());
afterEach(() => vi.useRealTimers());

describe('tab takeover', () => {
    it('a lone tab is active at once and leaves a hint', () => {
        const { tab, storage } = setup();
        const a = tab('a');
        expect(a.status).toBe('active');
        a.start();
        expect(a.status).toBe('active');
        expect(JSON.parse(storage.getItem(KEY)!).id).toBe('a');
    });

    it('a second tab is blocked while the first is active (RC-09)', () => {
        const { tab } = setup();
        const a = tab('a');
        a.start();
        const b = tab('b');
        expect(b.status).toBe('checking');
        b.start();
        expect(b.status).toBe('blocked');
        expect(a.status).toBe('active');
        vi.advanceTimersByTime(HELLO_WAIT_MS * 2);
        expect(b.status).toBe('blocked'); // the timeout no longer claims
    });

    it('Pakai tab ini makes this tab active and the other read-only', () => {
        const { tab, storage } = setup();
        const a = tab('a');
        a.start();
        const b = tab('b');
        b.start();
        b.takeOver();
        expect(a.status).toBe('blocked');
        expect(b.status).toBe('active'); // the release arrived at once
        expect(JSON.parse(storage.getItem(KEY)!).id).toBe('b');
        a.takeOver(); // and back again
        expect(a.status).toBe('active');
        expect(b.status).toBe('blocked');
    });

    it('takes over after the timeout when the other tab never answers (frozen or closed)', () => {
        const { tab } = setup();
        const a = tab('a');
        a.start();
        const b = tab('b');
        b.start();
        a.dispose(); // closed: no more answers
        b.takeOver();
        expect(b.status).toBe('blocked');
        vi.advanceTimersByTime(RELEASE_WAIT_MS);
        expect(b.status).toBe('active');
    });

    it('a stale hint of a crashed tab is cleared by the hello check', () => {
        const { tab, storage } = setup();
        storage.setItem(KEY, JSON.stringify({ id: 'ghost', at: 1 }));
        const b = tab('b');
        expect(b.status).toBe('checking');
        b.start();
        expect(b.status).toBe('checking');
        vi.advanceTimersByTime(HELLO_WAIT_MS);
        expect(b.status).toBe('active');
    });

    it('leaving the page releases the hint so the next tab starts active', () => {
        const { tab } = setup();
        const a = tab('a');
        a.start();
        a.dispose();
        const b = tab('b');
        expect(b.status).toBe('active');
    });

    it('two tabs started together: the earlier claim keeps the cart', () => {
        const open = bus();
        const storage = memory();
        const a = new TabCoordinator(KEY, 'a', open, storage, () => 10);
        const b = new TabCoordinator(KEY, 'b', open, storage, () => 20);
        a.start();
        b.start(); // b saw a's hint? no: b was built before a claimed, so it claims too
        expect(a.status).toBe('active');
        expect(b.status).toBe('blocked'); // b receives a's earlier claim... or yields on its own claim message
    });

    it('works as a single tab when no channel can be opened', () => {
        const a = new TabCoordinator(KEY, 'a', () => null, memory());
        a.start();
        expect(a.status).toBe('active');
    });

    it('notifies subscribers of status changes only', () => {
        const { tab } = setup();
        const a = tab('a');
        a.start();
        const b = tab('b');
        const seen: string[] = [];
        b.subscribe(() => seen.push(b.status));
        b.start();
        expect(seen).toEqual(['blocked']);
    });
});
