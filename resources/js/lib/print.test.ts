/**
 * Print buttons: the browser prints the page itself; the Android app, whose WebView ignores window.print(),
 * hands the page to the native Printer plugin (found on the owner's phone: Print did nothing, 2026-12-25).
 */
import { afterEach, describe, expect, it, vi } from 'vitest';

const nativePrint = vi.fn(() => Promise.resolve());
vi.mock('@capacitor/core', () => ({
    registerPlugin: vi.fn(() => new Proxy({}, { get: (_target, prop) => (prop === 'print' ? nativePrint : () => Promise.reject(new Error(`"Printer.${String(prop)}()" is not implemented on android`))) })),
}));

async function loadPrint(native: boolean) {
    if (native) vi.stubEnv('VITE_API_BASE_URL', 'https://aushvan.example.test');
    else vi.stubEnv('VITE_API_BASE_URL', '');
    vi.resetModules();
    return import('./print');
}

describe('printPage', () => {
    afterEach(() => {
        vi.unstubAllEnvs();
        vi.restoreAllMocks();
        nativePrint.mockClear();
    });

    it('in a browser prints through the window', async () => {
        const browserPrint = vi.spyOn(window, 'print').mockImplementation(() => undefined);
        const { printPage } = await loadPrint(false);
        await printPage();
        expect(browserPrint).toHaveBeenCalledTimes(1);
        expect(nativePrint).not.toHaveBeenCalled();
    });

    it('inside the app opens the native print dialog with the page title, registering the plugin once', async () => {
        const browserPrint = vi.spyOn(window, 'print').mockImplementation(() => undefined);
        const { registerPlugin } = await import('@capacitor/core');
        vi.mocked(registerPlugin).mockClear();
        const { printPage } = await loadPrint(true);
        await printPage('Bill 26-27/000001');
        await printPage('Bill 26-27/000002');
        expect(nativePrint).toHaveBeenCalledWith({ title: 'Bill 26-27/000001' });
        expect(nativePrint).toHaveBeenCalledTimes(2);
        expect(registerPlugin).toHaveBeenCalledTimes(1);
        expect(browserPrint).not.toHaveBeenCalled();
    });

    it('inside the app a native failure is logged, never thrown at the screen', async () => {
        nativePrint.mockImplementationOnce(() => Promise.reject(new Error('print_failed')));
        const logged = vi.spyOn(console, 'error').mockImplementation(() => undefined);
        const { printPage } = await loadPrint(true);
        await expect(printPage()).resolves.toBeUndefined();
        expect(logged).toHaveBeenCalled();
    });

    it('every Print button on the screens goes through printPage, none through window.print', async () => {
        const { readdir, readFile } = await import('node:fs/promises');
        const { join } = await import('node:path');
        const offenders: string[] = [];
        const walk = async (dir: string) => {
            for (const entry of await readdir(dir, { withFileTypes: true })) {
                const path = join(dir, entry.name);
                if (entry.isDirectory()) await walk(path);
                else if (/\.tsx?$/.test(entry.name) && !/\.test\.tsx?$/.test(entry.name) && !path.endsWith('print.ts')) {
                    if ((await readFile(path, 'utf8')).includes('window.print(')) offenders.push(path);
                }
            }
        };
        await walk('resources/js'); // Vitest runs from the project root
        expect(offenders).toEqual([]);
    });
});
