// Commit safety CS-03…CS-05 and RC-01 (COMMON-STANDARD §8, docs/04 §9.2, §9.5) as a framework-free state machine:
// one request in flight, the client_uuid kept until the outcome is definitive, a 20 s give-up that asks the server
// what happened, and a new uuid only after a success or a rejection that requires changes.

export const COMMIT_TIMEOUT_MS = 20_000;

/** Rejections that need the user to change something: the next attempt gets a new key (CS-04). */
export const CHANGE_REQUIRED_CODES = new Set([
    'PRICE_CHANGED',
    'INSUFFICIENT_STOCK',
    'PRODUCT_NOT_SELLABLE',
    'VALIDATION',
    'IDEMPOTENCY_CONFLICT',
    'SHIFT_NOT_OPEN',
    'SHIFT_COUNTED',
]);

export type CommitState = 'idle' | 'sending' | 'checking' | 'locked';

/** The shape of HttpError the machine relies on. */
export type CommitError = {
    status: number;
    code: string;
    body?: { details?: Record<string, unknown>; fields?: Record<string, unknown> } | null;
};

export type StatusReply<R> = { recorded: true; result: R } | { recorded: false };

export type CommitOutcome<R> =
    | { kind: 'success'; result: R }
    | { kind: 'rejected'; error: CommitError; renewed: boolean }
    | { kind: 'not-recorded' }
    | { kind: 'unknown' }
    | { kind: 'ignored' };

export type CommitDeps<B, R> = {
    send: (uuid: string, body: B, signal: AbortSignal) => Promise<R>;
    status: (uuid: string) => Promise<StatusReply<R>>;
    newUuid: () => string;
    /** Called whenever the kept uuid changes so the caller can persist it with the draft (RC-04). */
    onUuid?: (uuid: string | null) => void;
    timeoutMs?: number;
};

const TIMEOUT = Symbol('timeout');

export class CommitSession<B, R> {
    private _state: CommitState = 'idle';
    private _uuid: string | null;
    private listeners = new Set<() => void>();

    constructor(
        private deps: CommitDeps<B, R>,
        initialUuid: string | null = null,
    ) {
        this._uuid = initialUuid;
    }

    get state(): CommitState {
        return this._state;
    }

    get uuid(): string | null {
        return this._uuid;
    }

    /** CS-03: a request or a status check is under way (or the outcome is still unknown). */
    get busy(): boolean {
        return this._state !== 'idle';
    }

    subscribe(listener: () => void): () => void {
        this.listeners.add(listener);
        return () => this.listeners.delete(listener);
    }

    async submit(body: B): Promise<CommitOutcome<R>> {
        if (this._state !== 'idle') return { kind: 'ignored' };
        if (this._uuid === null) this.setUuid(this.deps.newUuid());
        const uuid = this._uuid as string;
        this.setState('sending');

        const controller = new AbortController();
        let timer: ReturnType<typeof setTimeout> | undefined;
        const timeout = new Promise<typeof TIMEOUT>((resolve) => {
            timer = setTimeout(() => {
                controller.abort();
                resolve(TIMEOUT);
            }, this.deps.timeoutMs ?? COMMIT_TIMEOUT_MS);
        });

        try {
            const first = this.deps.send(uuid, body, controller.signal);
            first.catch(() => undefined);
            const result = await Promise.race([first, timeout]);
            if (result === TIMEOUT) return await this.resolveUnknown();
            this.setUuid(null);
            this.setState('idle');
            return { kind: 'success', result };
        } catch (e) {
            const error = e as CommitError;
            const definite = typeof error.status === 'number' && error.status >= 400 && error.status < 500;
            if (!definite) return await this.resolveUnknown();
            const renewed = CHANGE_REQUIRED_CODES.has(error.code);
            if (renewed) this.setUuid(null);
            this.setState('idle');
            return { kind: 'rejected', error, renewed };
        } finally {
            clearTimeout(timer);
        }
    }

    /** RC-01 / RC-04: asks the server about the kept uuid (also on load and from "Periksa lagi"). */
    async check(): Promise<CommitOutcome<R>> {
        if (this._uuid === null || this._state === 'sending' || this._state === 'checking') return { kind: 'ignored' };
        return this.resolveUnknown();
    }

    private async resolveUnknown(): Promise<CommitOutcome<R>> {
        const uuid = this._uuid as string;
        this.setState('checking');
        try {
            const reply = await this.deps.status(uuid);
            if (reply.recorded) {
                this.setUuid(null);
                this.setState('idle');
                return { kind: 'success', result: reply.result };
            }
            // Not recorded is final only for the resubmission: the same uuid is sent again, never a new one.
            this.setState('idle');
            return { kind: 'not-recorded' };
        } catch {
            this.setState('locked');
            return { kind: 'unknown' };
        }
    }

    private setUuid(uuid: string | null): void {
        this._uuid = uuid;
        this.deps.onUuid?.(uuid);
    }

    private setState(state: CommitState): void {
        this._state = state;
        for (const l of this.listeners) l();
    }
}
