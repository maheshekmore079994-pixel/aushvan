/**
 * The Android app (Capacitor) is the same React build pointed at the shop's live server. It cannot use the
 * browser's cookie session, so it signs in with a Sanctum bearer token (POST /auth/token, D-069) and keeps
 * that token in the phone's secure storage (Android Keystore). In the browser build VITE_API_BASE_URL is
 * empty, nothing here runs, and the cookie session works as before.
 */

export const API_BASE: string = (import.meta.env.VITE_API_BASE_URL as string | undefined) ?? '';

/** True inside the Android app: requests go to API_BASE with a bearer token instead of the same origin. */
export const isNative = API_BASE !== '';

const TOKEN_KEY = 'aushvan.token';
let cached: string | null | undefined;

async function storage() {
    const { SecureStoragePlugin } = await import('capacitor-secure-storage-plugin');
    return SecureStoragePlugin;
}

export async function loadToken(): Promise<string | null> {
    if (!isNative) return null;
    if (cached !== undefined) return cached;
    try {
        cached = (await (await storage()).get({ key: TOKEN_KEY })).value || null;
    } catch {
        cached = null; // nothing stored yet
    }
    return cached;
}

export async function saveToken(token: string): Promise<void> {
    cached = token;
    await (await storage()).set({ key: TOKEN_KEY, value: token });
}

export async function clearToken(): Promise<void> {
    cached = null;
    try {
        await (await storage()).remove({ key: TOKEN_KEY });
    } catch {
        // already gone
    }
}

/** "Samsung SM-A125F" and the like, so the owner can tell tokens apart; never a secret. */
export async function deviceName(): Promise<string> {
    try {
        const { Device } = await import('@capacitor/device');
        const info = await Device.getInfo();
        return `${info.manufacturer ?? ''} ${info.model ?? ''}`.trim().slice(0, 100) || 'Android phone';
    } catch {
        return 'Android phone';
    }
}
