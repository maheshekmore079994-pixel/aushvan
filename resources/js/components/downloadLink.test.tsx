/**
 * Inside the Android app a download link must fetch the file with the bearer token and hand it to the share
 * sheet; in the browser it stays a plain link. The native build is recognised by VITE_API_BASE_URL at module
 * load, so the native tests stub it and import the component afresh.
 */
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vitest';

const SERVER = 'https://shop.example.test';
const writeFile = vi.fn(async () => ({ uri: 'file:///cache/downloads/x' }));
const share = vi.fn(async () => ({}));

vi.mock('@capacitor/filesystem', () => ({ Filesystem: { writeFile }, Directory: { Cache: 'CACHE' } }));
vi.mock('@capacitor/share', () => ({ Share: { share } }));
vi.mock('capacitor-secure-storage-plugin', () => ({ SecureStoragePlugin: { get: async () => ({ value: 'tok-123' }), set: async () => ({ value: true }), remove: async () => ({ value: true }) } }));

async function loadNative() {
    vi.stubEnv('VITE_API_BASE_URL', SERVER);
    vi.resetModules();
    const [{ DownloadLink, fileName }, { default: i18n }] = await Promise.all([import('./DownloadLink'), import('@/lib/i18n')]);
    await i18n.changeLanguage('en');
    return { DownloadLink, fileName };
}

afterEach(() => {
    vi.unstubAllEnvs();
    vi.unstubAllGlobals();
    writeFile.mockClear();
    share.mockClear();
});

describe('DownloadLink in the browser', () => {
    it('is a plain link the browser follows', async () => {
        vi.resetModules();
        const { DownloadLink } = await import('./DownloadLink');
        const fetchSpy = vi.fn();
        vi.stubGlobal('fetch', fetchSpy);
        render(
            <DownloadLink href="/api/v1/products/export" className="x">
                Export
            </DownloadLink>,
        );
        const link = screen.getByRole('link', { name: 'Export' });
        expect(link).toHaveAttribute('href', '/api/v1/products/export');
        expect(link).toHaveAttribute('download');
        // Clicking is left to the browser (jsdom does not navigate); no fetch is made by the component.
        link.addEventListener('click', (e) => e.preventDefault());
        await userEvent.click(link);
        expect(fetchSpy).not.toHaveBeenCalled();
    });
});

describe('DownloadLink inside the Android app', () => {
    it('fetches the file with the bearer token, writes it to the cache and opens the share sheet', async () => {
        const { DownloadLink } = await loadNative();
        const fetchSpy = vi.fn(async () => new Response('a,b\n1,2', { status: 200, headers: { 'Content-Disposition': 'attachment; filename="aushvan-products.csv"' } }));
        vi.stubGlobal('fetch', fetchSpy);
        render(
            <DownloadLink href={`${SERVER}/api/v1/products/export`} className="x">
                Export
            </DownloadLink>,
        );
        const link = screen.getByRole('link', { name: 'Export' });
        expect(link).not.toHaveAttribute('download');
        await userEvent.click(link);

        await waitFor(() => expect(share).toHaveBeenCalledTimes(1));
        expect(fetchSpy).toHaveBeenCalledWith(`${SERVER}/api/v1/products/export`, expect.objectContaining({ headers: { Authorization: 'Bearer tok-123' } }));
        expect(writeFile).toHaveBeenCalledWith(expect.objectContaining({ path: 'downloads/aushvan-products.csv', directory: 'CACHE', data: btoa('a,b\n1,2') }));
        expect(share).toHaveBeenCalledWith({ title: 'aushvan-products.csv', files: ['file:///cache/downloads/x'] });
    });

    it('does not open the share sheet when the server refuses', async () => {
        const { DownloadLink } = await loadNative();
        vi.stubGlobal('fetch', vi.fn(async () => new Response('{"message":"Unauthenticated."}', { status: 401 })));
        render(
            <DownloadLink href={`${SERVER}/api/v1/backups/3/download`} className="x">
                Download
            </DownloadLink>,
        );
        await userEvent.click(screen.getByRole('link', { name: 'Download' }));
        await waitFor(() => expect(screen.getByRole('link', { name: 'Download' })).not.toHaveAttribute('aria-busy'));
        expect(writeFile).not.toHaveBeenCalled();
        expect(share).not.toHaveBeenCalled();
    });

    it('names the file from the server header, else from the address', async () => {
        const { fileName } = await loadNative();
        expect(fileName('attachment; filename="AUSHVAN-backup-jay-20261126.zip"', '/x')).toBe('AUSHVAN-backup-jay-20261126.zip');
        expect(fileName("attachment; filename*=UTF-8''%E0%A4%B5%E0%A4%BF%E0%A4%95%E0%A5%8D%E0%A4%B0%E0%A5%80.pdf", '/x')).toBe('विक्री.pdf');
        expect(fileName(null, `${SERVER}/api/v1/reports/sales_summary/export?from=2026-12-01&format=xlsx&lang=mr`)).toBe('export.xlsx');
        expect(fileName(null, `${SERVER}/api/v1/products/import/template`)).toBe('template');
        expect(fileName('attachment; filename="a/b:c?.csv"', '/x')).toBe('a-b-c-.csv');
    });
});
