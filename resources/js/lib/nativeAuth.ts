/**
 * The Android app (Capacitor) is the same React build pointed at the shop's live server. It cannot use the
 * browser's cookie session, so it signs in with a Sanctum bearer token (POST /auth/token, D-069) and keeps
 * that token in the phone's secure storage (Android Keystore). In the browser build VITE_API_BASE_URL is
 * empty, nothing here runs, and the cookie session works as before.
 *
 * The keystore is slow to answer on some phones (its first use generates a key pair and can take many
 * seconds, or never return). Nothing here may wait on it for long: every storage call has a timeout, and
 * a storage that does not answer counts as "no token stored" so the app starts at the sign-in screen.
 */

export const API_BASE: string = (import.meta.env.VITE_API_BASE_URL as string | undefined) ?? '';

/** True inside the Android app: requests go to API_BASE with a bearer token instead of the same origin. */
export const isNative = API_BASE !== '';

/** How long one secure-storage call may take before the app stops waiting for it. */
export const STORAGE_TIMEOUT_MS = 3000;

const TOKEN_KEY = 'aushvan.token';
let cached: string | null | undefined;

export class StorageTimeout extends Error {}

function withTimeout<T>(work: Promise<T>, ms: number): Promise<T> {
    return new Promise<T>((resolve, reject) => {
        const timer = setTimeout(() => reject(new StorageTimeout(`secure storage did not answer within ${ms} ms`)), ms);
        work.then(
            (value) => {
                clearTimeout(timer);
                resolve(value);
            },
            (error: unknown) => {
                clearTimeout(timer);
                reject(error);
            },
        );
    });
}

async function storage() {
    const { SecureStoragePlugin } = await withTimeout(import('capacitor-secure-storage-plugin'), STORAGE_TIMEOUT_MS);
    return SecureStoragePlugin;
}

/** The stored token, or null when none is stored or the phone's storage does not answer. Never throws. */
export async function loadToken(): Promise<string | null> {
    if (!isNative) return null;
    if (cached !== undefined) return cached;
    try {
        const plugin = await storage();
        cached = (await withTimeout(plugin.get({ key: TOKEN_KEY }), STORAGE_TIMEOUT_MS)).value || null;
    } catch (error) {
        // Nothing stored yet (first launch) or the keystore did not answer: start signed out rather than wait.
        if (error instanceof StorageTimeout) console.warn('AUSHVAN: secure storage did not answer; starting signed out.');
        cached = null;
    }
    return cached;
}

/** Keeps the token for this run at once; persisting it may fail or time out, then the next launch asks again. */
export async function saveToken(token: string): Promise<void> {
    cached = token;
    try {
        await withTimeout((await storage()).set({ key: TOKEN_KEY, value: token }), STORAGE_TIMEOUT_MS);
    } catch (error) {
        console.warn('AUSHVAN: could not keep the sign-in on this phone.', error instanceof Error ? error.message : error);
    }
}

export async function clearToken(): Promise<void> {
    cached = null;
    try {
        await withTimeout((await storage()).remove({ key: TOKEN_KEY }), STORAGE_TIMEOUT_MS);
    } catch {
        // already gone, or storage not answering: the in-memory copy is gone either way
    }
}

/** "Samsung SM-A125F" and the like, so the owner can tell tokens apart; never a secret. */
export async function deviceName(): Promise<string> {
    try {
        const { Device } = await import('@capacitor/device');
        const info = await withTimeout(Device.getInfo(), STORAGE_TIMEOUT_MS);
        return `${info.manufacturer ?? ''} ${info.model ?? ''}`.trim().slice(0, 100) || 'Android phone';
    } catch {
        return 'Android phone';
    }
}
