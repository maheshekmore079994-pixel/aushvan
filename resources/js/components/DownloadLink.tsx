import { useState, type MouseEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { useToast } from '@/components/toast';
import { ApiError, NetworkError, REQUEST_TIMEOUT_MS } from '@/lib/api';
import { isNative, loadToken } from '@/lib/nativeAuth';

/**
 * A link to a file the server produces (export, template, backup). In the browser it is a plain link: the
 * cookie session applies and the browser saves the file. Inside the Android app a plain link would carry no
 * bearer token (401), so there the file is fetched with the token, written to the app's cache folder and
 * handed to Android's share sheet (save to Files, WhatsApp, Drive, …).
 */
export function DownloadLink({ href, className, children, title }: { href: string; className?: string; children: ReactNode; title?: string }) {
    const { t } = useTranslation();
    const toast = useToast();
    const [busy, setBusy] = useState(false);

    async function onClick(event: MouseEvent<HTMLAnchorElement>) {
        if (!isNative) return; // the browser follows the link itself
        event.preventDefault();
        if (busy) return;
        setBusy(true);
        try {
            await downloadAndShare(href, title);
        } catch (e) {
            if (e instanceof ApiError && e.status === 401) toast('error', t('errors.unauthenticated'));
            else if (e instanceof NetworkError) toast('error', t('app.no_connection_help'));
            else if (!(e instanceof ShareCancelled)) toast('error', t('app.error_generic'));
        } finally {
            setBusy(false);
        }
    }

    return (
        <a href={href} className={className} onClick={onClick} aria-busy={busy || undefined} download={isNative ? undefined : true}>
            {children}
        </a>
    );
}

class ShareCancelled extends Error {}

/** Fetches the file with the bearer token and opens the share sheet on it. Exported for tests. */
export async function downloadAndShare(href: string, title?: string): Promise<string> {
    const token = await loadToken();
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS * 4); // a report PDF can take a while
    let response: Response;
    try {
        response = await fetch(href, { headers: token ? { Authorization: `Bearer ${token}` } : {}, signal: controller.signal });
    } catch {
        throw new NetworkError();
    } finally {
        clearTimeout(timer);
    }
    if (!response.ok) throw new ApiError(response.status, response.statusText || 'download failed');

    const name = fileName(response.headers.get('Content-Disposition'), href);
    const data = toBase64(new Uint8Array(await response.arrayBuffer()));
    const [{ Filesystem, Directory }, { Share }] = await Promise.all([import('@capacitor/filesystem'), import('@capacitor/share')]);
    const written = await Filesystem.writeFile({ path: `downloads/${name}`, data, directory: Directory.Cache, recursive: true });
    try {
        await Share.share({ title: title ?? name, files: [written.uri] });
    } catch (e) {
        // The person closed the sheet without choosing an app: nothing to report.
        if (e instanceof Error && /cancel/i.test(e.message)) throw new ShareCancelled(e.message);
        throw e;
    }
    return name;
}

/** The server's file name (attachment; filename="…"), else the last path segment. Exported for tests. */
export function fileName(disposition: string | null, href: string): string {
    const utf8 = disposition?.match(/filename\*=UTF-8''([^;]+)/i);
    if (utf8) return safe(decodeURIComponent(utf8[1]));
    const plain = disposition?.match(/filename="?([^";]+)"?/i);
    if (plain) return safe(plain[1]);
    const path = href.split('?')[0].split('/').filter(Boolean);
    const last = path[path.length - 1] ?? 'download';
    const format = href.match(/[?&]format=(\w+)/)?.[1];
    return safe(format && !last.includes('.') ? `${last}.${format}` : last);
}

function safe(name: string): string {
    return name.replace(/[\\/:*?"<>|]+/g, '-').trim() || 'download';
}

/** Base64 of the bytes, in slices so a large PDF does not blow the argument list. */
function toBase64(bytes: Uint8Array): string {
    let binary = '';
    for (let i = 0; i < bytes.length; i += 0x8000) binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000));
    return btoa(binary);
}
