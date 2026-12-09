/**
 * Thin wrapper over fetch for the Laravel API. In the browser: same origin, session cookie, CSRF.
 * In the Android app (lib/nativeAuth): the live server's address and a bearer token, no cookies.
 */
import { API_BASE, clearToken, isNative, loadToken } from '@/lib/nativeAuth';

/** Absolute address of an API path, for links the browser follows itself (downloads). */
export function apiUrl(path: string): string {
    return `${API_BASE}/api/v1${path}`;
}

export class ApiError extends Error {
    constructor(
        public status: number,
        message: string,
        public code?: string,
        public fieldErrors: Record<string, string[]> = {},
        /** The whole error answer, for rule refusals that carry extra details. */
        public payload: Record<string, unknown> = {},
    ) {
        super(message);
    }

    /** First error for a field, e.g. errors.first('gstin'). */
    first(field: string): string | undefined {
        return this.fieldErrors[field]?.[0];
    }
}

/** No answer from the server at all: internet or server is down. */
export class NetworkError extends Error {}

function csrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return match ? decodeURIComponent(match[1]) : '';
}

/** No request may keep a screen on "Loading…" for longer than this. */
export const REQUEST_TIMEOUT_MS = 30_000;

type Options = {
    method?: 'GET' | 'POST' | 'PUT' | 'DELETE';
    body?: unknown;
    /** Sent with requests that create something, so a retry never creates it twice. */
    idempotencyKey?: string;
    /**
     * false for public endpoints (app status, setup, sign-in): no token is looked up, so the app can start
     * without waiting for the phone's secure storage. Everything else sends the token.
     */
    auth?: boolean;
    /** Overrides REQUEST_TIMEOUT_MS for one request. */
    timeoutMs?: number;
};

async function send(path: string, options: Options): Promise<Response> {
    const headers: Record<string, string> = { Accept: 'application/json' };
    if (isNative) {
        if (options.auth !== false) {
            const token = await loadToken();
            if (token) headers.Authorization = `Bearer ${token}`;
        }
    } else {
        headers['X-XSRF-TOKEN'] = csrfToken();
    }
    const upload = options.body instanceof FormData; // the browser sets the multipart boundary itself
    if (options.body !== undefined && !upload) headers['Content-Type'] = 'application/json';
    if (options.idempotencyKey) headers['Idempotency-Key'] = options.idempotencyKey;

    const abort = new AbortController();
    const timer = setTimeout(() => abort.abort(), options.timeoutMs ?? REQUEST_TIMEOUT_MS);
    try {
        return await fetch(apiUrl(path), {
            method: options.method ?? 'GET',
            headers,
            credentials: isNative ? 'omit' : 'same-origin',
            body: options.body === undefined ? undefined : upload ? (options.body as FormData) : JSON.stringify(options.body),
            signal: abort.signal,
        });
    } catch {
        throw new NetworkError('No connection'); // unreachable server, or no answer within the timeout
    } finally {
        clearTimeout(timer);
    }
}

let onSignedOut: (() => void) | null = null;

/** The app registers what to do when the server says the session has ended (expired, or the user was switched off). */
export function setSignedOutHandler(handler: (() => void) | null): void {
    onSignedOut = handler;
}

export async function api<T>(path: string, options: Options = {}): Promise<T> {
    let response = await send(path, options);

    // Session token went stale (page open for a long time): refresh it once and retry.
    if (response.status === 419 && !isNative) {
        try {
            await fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' });
        } catch {
            throw new NetworkError('No connection');
        }
        response = await send(path, options);
    }

    if (response.status === 401 && path !== '/auth/me' && path !== '/auth/login' && path !== '/auth/token') {
        if (isNative) await clearToken(); // revoked or expired on the server: forget it on the phone too
        onSignedOut?.();
    }

    if (response.status === 204) return undefined as T;

    const data = await response.json().catch(() => null);

    if (!response.ok) {
        throw new ApiError(response.status, data?.message ?? 'Something went wrong', data?.code, data?.errors ?? {}, data ?? {});
    }

    return data as T;
}

/**
 * Unique key for one "create" action. Reuse the same key when retrying the same action.
 * crypto.randomUUID exists only on https/localhost; a phone opening the shop PC over plain http has none,
 * so the key is made from getRandomValues, which every browser has.
 */
export function newIdempotencyKey(): string {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
    return hex.slice(0, 8) + '-' + hex.slice(8, 12) + '-' + hex.slice(12, 16) + '-' + hex.slice(16, 20) + '-' + hex.slice(20);
}
