// RC-09 second Kasir tab (P2): at most one tab per user and outlet edits the cart. A new tab asks the others
// whether one is active; if so it is blocked ("Kasir sudah terbuka di tab lain.") until the user presses
// "Pakai tab ini" (POS-TAKEOVER), which blocks the other tab and loads the cart here.
//
// Messages travel over a BroadcastChannel (a storage-event fallback covers browsers without it). The cart itself
// stays in localStorage `kasir.cart.v1.{user}.{outlet}` (RC-04): the tab that becomes active mounts the register
// again and reads it, so nothing is copied between tabs. A hint key in localStorage lets a lone tab start at once;
// it is only a hint, a stale one (crash) is cleared by the 'hello' check.

export type TabStatus = 'checking' | 'active' | 'blocked';

type Message =
    | { type: 'hello'; id: string }
    | { type: 'active'; id: string; at: number }
    | { type: 'claim'; id: string; at: number }
    | { type: 'takeover'; id: string }
    | { type: 'released'; id: string };

export type ChannelLike = {
    post: (m: Message) => void;
    listen: (handler: (m: Message) => void) => void;
    close: () => void;
};

type StorageLike = Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>;

export const HELLO_WAIT_MS = 100;
export const RELEASE_WAIT_MS = 150;

export const tabKey = (userId: number, outletId: number) => `kasir.tab.v1.${userId}.${outletId}`;

/** BroadcastChannel when the browser has it, otherwise storage events (which fire in the other tabs only). */
export function openChannel(key: string): ChannelLike | null {
    if (typeof window === 'undefined') return null;
    if (typeof BroadcastChannel !== 'undefined') {
        const bc = new BroadcastChannel(key);
        return {
            post: (m) => bc.postMessage(m),
            listen: (h) => {
                bc.onmessage = (e: MessageEvent<Message>) => h(e.data);
            },
            close: () => bc.close(),
        };
    }
    try {
        const slot = `${key}.msg`;
        let handler: ((m: Message) => void) | null = null;
        const onStorage = (e: StorageEvent) => {
            if (e.key !== slot || !e.newValue) return;
            try {
                handler?.((JSON.parse(e.newValue) as { m: Message }).m);
            } catch {
                // Ignore a malformed message.
            }
        };
        window.addEventListener('storage', onStorage);
        return {
            post: (m) => window.localStorage.setItem(slot, JSON.stringify({ m, n: Math.random() })),
            listen: (h) => {
                handler = h;
            },
            close: () => window.removeEventListener('storage', onStorage),
        };
    } catch {
        return null;
    }
}

export class TabCoordinator {
    private current: TabStatus;
    private claimedAt = 0;
    private readonly listeners = new Set<() => void>();
    private channel: ChannelLike | null = null;
    private timer: ReturnType<typeof setTimeout> | undefined;
    private started = false;

    constructor(
        private readonly key: string,
        private readonly id: string,
        private readonly open: (key: string) => ChannelLike | null,
        private readonly storage: StorageLike | null,
        private readonly now: () => number = () => Date.now(),
    ) {
        // A lone tab (no hint) starts active so the register renders at once; a hint means another tab may be alive.
        this.current = this.hint() === null ? 'active' : 'checking';
    }

    get status(): TabStatus {
        return this.current;
    }

    subscribe = (listener: () => void): (() => void) => {
        this.listeners.add(listener);
        return () => this.listeners.delete(listener);
    };

    /** Joins the channel and settles the status. Idempotent; `dispose` makes it restartable (React strict mode). */
    start(): void {
        if (this.started) return;
        this.started = true;
        this.channel = this.open(this.key);
        if (!this.channel) {
            this.claim(); // no way to talk to other tabs: behave as a single tab
            return;
        }
        this.channel.listen((m) => this.receive(m));
        if (this.hint() === null) {
            this.claim();
        } else {
            this.set('checking');
            this.wait(HELLO_WAIT_MS); // nobody answered: the hint was stale
            this.channel.post({ type: 'hello', id: this.id });
        }
    }

    /** POS-TAKEOVER: this tab becomes the active one; the other turns read-only. */
    takeOver(): void {
        if (this.current === 'active') return;
        // Give the other tab a moment to stop writing the cart; a frozen or closed tab simply times out.
        this.wait(RELEASE_WAIT_MS);
        this.channel?.post({ type: 'takeover', id: this.id });
    }

    dispose(): void {
        this.stopWaiting();
        if (this.current === 'active' && this.hint()?.id === this.id) this.storage?.removeItem(this.key);
        this.channel?.close();
        this.channel = null;
        this.started = false;
    }

    private receive(m: Message): void {
        if (m.id === this.id) return;
        switch (m.type) {
            case 'hello':
                if (this.current === 'active') this.channel?.post({ type: 'active', id: this.id, at: this.claimedAt });
                break;
            case 'active':
                if (this.current === 'checking') {
                    this.stopWaiting();
                    this.set('blocked');
                }
                break;
            case 'takeover':
                if (this.current !== 'blocked') {
                    this.stopWaiting();
                    this.set('blocked');
                }
                this.channel?.post({ type: 'released', id: this.id });
                break;
            case 'released':
                // The other tab let go: finish our own takeover without waiting for the timeout.
                if (this.current === 'blocked' && this.timer !== undefined) this.claim();
                break;
            case 'claim':
                // Two tabs that started together: the earlier claim (ties: the lower id) keeps the cart.
                if (
                    this.current === 'active' &&
                    (m.at < this.claimedAt || (m.at === this.claimedAt && m.id < this.id))
                ) {
                    this.set('blocked');
                }
                break;
        }
    }

    private wait(ms: number): void {
        this.stopWaiting();
        this.timer = setTimeout(() => this.claim(), ms);
    }

    private stopWaiting(): void {
        clearTimeout(this.timer);
        this.timer = undefined;
    }

    private claim(): void {
        this.stopWaiting();
        this.claimedAt = this.now();
        try {
            this.storage?.setItem(this.key, JSON.stringify({ id: this.id, at: this.claimedAt }));
        } catch {
            // A blocked storage only loses the quick-start hint.
        }
        this.set('active');
        this.channel?.post({ type: 'claim', id: this.id, at: this.claimedAt });
    }

    private hint(): { id: string; at: number } | null {
        try {
            const v = JSON.parse(this.storage?.getItem(this.key) ?? 'null') as { id?: unknown; at?: unknown } | null;
            return v && typeof v.id === 'string' && typeof v.at === 'number' ? { id: v.id, at: v.at } : null;
        } catch {
            return null;
        }
    }

    private set(next: TabStatus): void {
        if (next === this.current) return;
        this.current = next;
        this.listeners.forEach((l) => l());
    }
}
