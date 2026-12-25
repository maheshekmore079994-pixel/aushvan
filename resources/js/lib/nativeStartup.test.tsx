/**
 * The Android app's start: the public status request must not wait for the phone's secure storage, a
 * storage that fails or hangs must not keep the app on "Loading…", and a stored token must be sent as Bearer.
 * The native build is recognised by VITE_API_BASE_URL, which is read when the modules load, so each test
 * stubs the variable and imports the app afresh.
 */
import { readFile } from 'node:fs/promises';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { afterEach, describe, expect, it, vi } from 'vitest';

const SERVER = 'https://shop.test';

const storage = vi.hoisted(() => ({
    get: vi.fn<(args: { key: string }) => Promise<{ value: string }>>(),
    set: vi.fn(async () => ({ value: true })),
    remove: vi.fn(async () => ({ value: true })),
}));

/**
 * Behaves like a real Capacitor plugin: a proxy that answers *every* property name, including `then`, with
 * a native call that fails. A promise resolved with such an object calls its `then` and never settles; the
 * phone app hung on "Loading…" this way on 2026-12-25. Mocking plugins as plain objects hid the bug.
 */
const capacitorPlugin = vi.hoisted(
    () =>
        <T extends object>(methods: T): T =>
            new Proxy(methods, {
                get(target, prop) {
                    if (prop in target) return target[prop as keyof T];
                    return () => Promise.reject(new Error(`"Plugin.${String(prop)}()" is not implemented on android`));
                },
            }),
);
vi.mock('capacitor-secure-storage-plugin', () => ({ SecureStoragePlugin: capacitorPlugin(storage) }));
vi.mock('@capacitor/device', () => ({
    Device: capacitorPlugin({ getInfo: async () => ({ manufacturer: 'Samsung', model: 'SM-A125F' }) }),
}));

const cashier = {
    id: 2,
    name: 'Ravi',
    username: 'ravi',
    locale: 'en',
    is_pharmacist: false,
    roles: ['cashier'],
    permissions: ['sales.create'],
    store: { id: 1, name: 'Shree Medical', village: 'Wadgaon' },
};
const status = { needs_setup: false, languages: ['en', 'mr'] };

type Handler = () => { status: number; body: unknown } | Promise<never>;

/** Fake live server: routes are "METHOD /path" keys; records every call with its headers. */
function mockServer(routes: Record<string, Handler>) {
    const calls: { key: string; headers: Record<string, string> }[] = [];
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, init: RequestInit = {}) => {
            const key = `${init.method ?? 'GET'} ${url.replace(`${SERVER}/api/v1`, '')}`;
            calls.push({ key, headers: (init.headers ?? {}) as Record<string, string> });
            const handler = routes[key];
            if (!handler) throw new Error(`Unexpected request: ${key}`);
            const result = await handler();
            return new Response(JSON.stringify(result.body), { status: result.status });
        }),
    );
    return calls;
}

/** A request that only ends when the caller gives up (respects the abort signal). */
function hangs(init: RequestInit): Promise<never> {
    return new Promise((_, reject) => init.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError'))));
}

const never = () => new Promise<never>(() => undefined);

async function loadNativeApp() {
    vi.stubEnv('VITE_API_BASE_URL', SERVER);
    vi.resetModules();
    const [{ App }, apiModule, auth, { default: i18n }] = await Promise.all([
        import('@/app'),
        import('@/lib/api'),
        import('@/lib/nativeAuth'),
        import('@/lib/i18n'),
    ]);
    await i18n.changeLanguage('en');
    return { App, ...apiModule, ...auth };
}

function renderApp(App: () => React.JSX.Element) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    return render(
        <QueryClientProvider client={client}>
            <MemoryRouter initialEntries={['/']}>
                <App />
            </MemoryRouter>
        </QueryClientProvider>,
    );
}

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllEnvs();
    vi.unstubAllGlobals();
    storage.get.mockReset();
});

describe('Android app start', () => {
    it('the stylesheet names the screens as Tailwind sources (the app build has another Vite root and found none)', async () => {
        const css = await readFile('resources/css/app.css', 'utf8'); // Vitest runs from the project root
        expect(css).toMatch(/@source '\.\.\/js';/);
        expect(css).toMatch(/@source '\.\.\/\.\.\/mobile\/web';/);
    });

    it('the bars keep clear of the status bar and the gesture bar (the page runs edge to edge inside the app)', async () => {
        const css = await readFile('resources/css/app.css', 'utf8');
        const layout = await readFile('resources/js/layout/AppLayout.tsx', 'utf8');
        const pos = await readFile('resources/js/features/sales/PosPage.tsx', 'utf8');
        const dialog = await readFile('resources/js/components/ui.tsx', 'utf8');

        expect(css).toMatch(/@utility pt-safe \{\s*padding-top: env\(safe-area-inset-top, 0px\);/);
        expect(css).toMatch(/@utility pb-safe \{\s*padding-bottom: env\(safe-area-inset-bottom, 0px\);/);
        expect(css).toMatch(/@utility above-bottom-bar \{\s*bottom: calc\(3\.5rem \+ env\(safe-area-inset-bottom, 0px\)\);/);
        // The header and the phone drawer sit under the status bar; the bottom bar and the footer above the gesture bar.
        expect(layout).toMatch(/<header className="pt-safe /);
        expect(layout).toMatch(/'pt-safe pb-safe fixed inset-y-0 left-0 /);
        expect(layout).toMatch(/<nav className="pb-safe fixed inset-x-0 bottom-0 /);
        expect(layout).toMatch(/<footer className="pb-bar /);
        // Nothing may widen the page: Android's WebView lays the page out at the content width and the bottom bar leaves the screen.
        expect(layout).toMatch(/<div className="flex min-w-0 flex-1 flex-col overflow-x-clip">/);
        expect(pos).toMatch(/className="above-bottom-bar fixed inset-x-0 /);
        expect(dialog).toMatch(/className="max-h-safe m-auto /);
    });

    it('a finished page animation leaves no transform behind (a transform would pin fixed children, such as the POS Pay strip, to the page)', async () => {
        const css = await readFile('resources/css/app.css', 'utf8');
        for (const name of ['rise', 'pop']) {
            const rule = css.match(new RegExp(`\\.animate-${name} \\{[^}]*\\}`))?.[0] ?? '';
            expect(rule).toMatch(new RegExp(`animation: ${name} \\d+ms [^;]* backwards;`));
            expect(rule).not.toMatch(/ both;| forwards;/);
        }
    });

    it('is native with the server address compiled in', async () => {
        const { isNative, apiUrl } = await loadNativeApp();
        expect(isNative).toBe(true);
        expect(apiUrl('/app/status')).toBe(`${SERVER}/api/v1/app/status`);
    });

    it('fresh install: no token stored, so the Sign in screen opens without asking the server who is signed in', async () => {
        storage.get.mockRejectedValue(new Error('Item with given key does not exist'));
        const calls = mockServer({ 'GET /app/status': () => ({ status: 200, body: status }) });
        const { App } = await loadNativeApp();
        renderApp(App);

        expect(await screen.findByRole('heading', { name: 'Sign in' })).toBeInTheDocument();
        expect(calls.map((c) => c.key)).toEqual(['GET /app/status']);
        expect(calls[0].headers.Authorization).toBeUndefined();
    });

    it('a public request with auth: false never touches token storage', async () => {
        storage.get.mockResolvedValue({ value: 'abc' });
        mockServer({
            'GET /app/status': () => ({ status: 200, body: status }),
            'GET /auth/me': () => ({ status: 200, body: cashier }),
        });
        const { api } = await loadNativeApp();

        await api('/app/status', { auth: false });
        expect(storage.get).not.toHaveBeenCalled();

        await api('/auth/me');
        expect(storage.get).toHaveBeenCalledTimes(1);
    });

    it('secure storage that never answers: status loads at once and the Sign in screen follows after the storage timeout', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        storage.get.mockImplementation(never);
        const calls = mockServer({ 'GET /app/status': () => ({ status: 200, body: status }) });
        const { App, STORAGE_TIMEOUT_MS } = await loadNativeApp();
        renderApp(App);

        await waitFor(() => expect(calls.map((c) => c.key)).toContain('GET /app/status'));
        expect(screen.queryByRole('heading', { name: 'Sign in' })).not.toBeInTheDocument();

        await vi.advanceTimersByTimeAsync(STORAGE_TIMEOUT_MS + 50);
        expect(await screen.findByRole('heading', { name: 'Sign in' })).toBeInTheDocument();
        expect(calls.map((c) => c.key)).not.toContain('GET /auth/me');
    });

    it('loadToken gives null when storage hangs, and the sign-in still keeps the token for this run', async () => {
        vi.useFakeTimers();
        storage.get.mockImplementation(never);
        storage.set.mockImplementationOnce(never);
        const { loadToken, saveToken, STORAGE_TIMEOUT_MS } = await loadNativeApp();

        const pending = loadToken();
        await vi.advanceTimersByTimeAsync(STORAGE_TIMEOUT_MS + 50);
        await expect(pending).resolves.toBeNull();

        const saving = saveToken('fresh');
        await vi.advanceTimersByTimeAsync(STORAGE_TIMEOUT_MS + 50);
        await expect(saving).resolves.toBeUndefined();
        await expect(loadToken()).resolves.toBe('fresh');
    });

    it('a stored token is sent as Bearer and the signed-in app opens', async () => {
        storage.get.mockResolvedValue({ value: 'tok-123' });
        const calls = mockServer({
            'GET /app/status': () => ({ status: 200, body: status }),
            'GET /auth/me': () => ({ status: 200, body: cashier }),
            'GET /store': () => ({ status: 200, body: { name: 'Shree Medical', village: 'Wadgaon', gst_mode: 'unregistered', settings: {} } }),
        });
        const { App } = await loadNativeApp();
        renderApp(App);

        expect(await screen.findByText('Getting your shop ready')).toBeInTheDocument();
        const me = calls.find((c) => c.key === 'GET /auth/me');
        expect(me?.headers.Authorization).toBe('Bearer tok-123');
        expect(calls.find((c) => c.key === 'GET /app/status')?.headers.Authorization).toBeUndefined();
        expect(screen.queryByRole('heading', { name: 'Sign in' })).not.toBeInTheDocument();
    });

    it('a request with no answer ends in NetworkError after the timeout', async () => {
        vi.stubGlobal('fetch', vi.fn((_url: string, init: RequestInit) => hangs(init)));
        const { api, NetworkError } = await loadNativeApp();

        await expect(api('/app/status', { auth: false, timeoutMs: 20 })).rejects.toBeInstanceOf(NetworkError);
    });

    it('a server that never answers at start shows the No connection screen with Try again instead of Loading forever', async () => {
        vi.useFakeTimers({ shouldAdvanceTime: true });
        storage.get.mockRejectedValue(new Error('Item with given key does not exist'));
        vi.stubGlobal('fetch', vi.fn((_url: string, init: RequestInit) => hangs(init)));
        const { App, REQUEST_TIMEOUT_MS } = await loadNativeApp();
        renderApp(App);

        expect(screen.getByText('Loading…')).toBeInTheDocument();
        await vi.advanceTimersByTimeAsync(REQUEST_TIMEOUT_MS + 50);

        expect(await screen.findByRole('button', { name: 'Try again' })).toBeInTheDocument();
        expect(screen.queryByText('Loading…')).not.toBeInTheDocument();
    });
});
