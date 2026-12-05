// JSON requests outside Inertia (Pencarian Cepat, catalog, commits). Errors follow the
// COMMON-STANDARD §3.3 envelope; the CSRF token comes from Laravel's XSRF-TOKEN cookie.

export type ApiErrorBody = {
    code: string;
    message: string;
    details?: Record<string, unknown>;
    fields?: Record<string, string[] | string>;
};

export class HttpError extends Error {
    constructor(
        public status: number,
        public body: ApiErrorBody | null,
    ) {
        super(body?.message ?? `HTTP ${status}`);
    }

    get code(): string {
        return this.body?.code ?? (this.status === 0 ? 'NETWORK' : 'SERVER_ERROR');
    }
}

function xsrfToken(): string {
    const m = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
    return m ? decodeURIComponent(m[1]) : '';
}

export async function requestJson<T>(
    method: 'GET' | 'POST' | 'PUT' | 'DELETE',
    url: string,
    body?: unknown,
    init: { signal?: AbortSignal; headers?: Record<string, string> } = {},
): Promise<{ status: number; data: T }> {
    let res: Response;
    try {
        res = await fetch(url, {
            method,
            credentials: 'same-origin',
            signal: init.signal,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(method !== 'GET' ? { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrfToken() } : {}),
                ...init.headers,
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
    } catch (e) {
        if (e instanceof DOMException && e.name === 'AbortError') throw e;
        throw new HttpError(0, null);
    }

    const text = await res.text();
    let data: unknown;
    try {
        data = text ? JSON.parse(text) : null;
    } catch {
        data = null;
    }

    if (!res.ok) {
        const envelope = (data as { error?: ApiErrorBody } | null)?.error ?? null;
        throw new HttpError(res.status, envelope);
    }

    return { status: res.status, data: data as T };
}

export const getJson = <T>(url: string, signal?: AbortSignal) => requestJson<T>('GET', url, undefined, { signal });
