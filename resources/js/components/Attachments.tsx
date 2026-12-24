import { useQueryClient } from '@tanstack/react-query';
import { Camera, FileText, Trash2 } from 'lucide-react';
import { useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, Button } from '@/components/ui';
import { useToast } from '@/components/toast';
import { api, ApiError } from '@/lib/api';

export type AttachmentKind = 'product_photo' | 'purchase_invoice' | 'prescription_photo';

export type Attachment = {
    id: number;
    kind: AttachmentKind;
    mime: string;
    is_image: boolean;
    size_bytes: number;
    original_name: string | null;
    url: string;
    thumb_url: string | null;
    created_at: string;
};

/** Sends one file; the server checks type and size and answers with the stored attachment. */
export async function uploadAttachment(kind: AttachmentKind, ownerId: number, file: File): Promise<Attachment> {
    const body = new FormData();
    body.set('kind', kind);
    body.set('owner_id', String(ownerId));
    body.set('file', file);
    return api<Attachment>('/attachments', { method: 'POST', body });
}

type Props = {
    kind: AttachmentKind;
    ownerId: number;
    items: Attachment[];
    /** Query keys to refresh after an upload or removal. */
    invalidate: readonly (readonly unknown[])[];
    canEdit: boolean;
    /** Who may remove; defaults to whoever may add (a prescription photo needs the medicine keeper). */
    canRemove?: boolean;
    /** Pictures only (product photo); otherwise a PDF is welcome too. */
    imagesOnly?: boolean;
    addLabel?: string;
    className?: string;
};

/**
 * Thumbnails (or a PDF link) with an "Add photo" button that opens the phone camera or a file picker.
 * One component for product photos, invoice scans and prescription photos.
 */
export function Attachments({ kind, ownerId, items, invalidate, canEdit, canRemove = canEdit, imagesOnly = false, addLabel, className }: Props) {
    const { t } = useTranslation();
    const toast = useToast();
    const queryClient = useQueryClient();
    const input = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState(false);
    const [removing, setRemoving] = useState<number | null>(null);
    const [error, setError] = useState<string | null>(null);

    const refresh = () => Promise.all(invalidate.map((key) => queryClient.invalidateQueries({ queryKey: key })));

    async function chosen(files: FileList | null) {
        const file = files?.[0];
        if (input.current) input.current.value = '';
        if (!file) return;
        setBusy(true);
        setError(null);
        try {
            await uploadAttachment(kind, ownerId, file);
            await refresh();
            toast('success', t('attach.added'));
        } catch (e) {
            if (e instanceof ApiError && e.status === 422) setError(e.first('file') ?? t('attach.rejected'));
            else if (e instanceof ApiError && e.status === 403) setError(t('app.forbidden'));
            else setError(t('app.error_generic'));
        } finally {
            setBusy(false);
        }
    }

    async function remove(item: Attachment) {
        if (removing !== item.id) {
            setRemoving(item.id); // first press asks, second press removes
            return;
        }
        setBusy(true);
        setError(null);
        try {
            await api(`/attachments/${item.id}`, { method: 'DELETE' });
            await refresh();
            toast('success', t('attach.removed'));
        } catch {
            setError(t('app.error_generic'));
        } finally {
            setRemoving(null);
            setBusy(false);
        }
    }

    return (
        <div className={className}>
            {error && (
                <div className="mb-2">
                    <Alert>{error}</Alert>
                </div>
            )}
            <div className="flex flex-wrap items-start gap-3">
                {items.map((item) => (
                    <figure key={item.id} className="relative w-28">
                        <a href={item.url} target="_blank" rel="noreferrer" className="block overflow-hidden rounded-lg border border-line bg-white" title={item.original_name ?? undefined}>
                            {item.is_image && item.thumb_url ? (
                                <img src={item.thumb_url} alt={item.original_name ?? t('attach.photo')} className="aspect-square w-full object-cover" loading="lazy" />
                            ) : (
                                <span className="flex aspect-square w-full flex-col items-center justify-center gap-1 px-2 text-center text-xs text-ink-soft">
                                    <FileText className="size-8 text-primary" aria-hidden />
                                    <span className="w-full truncate">{item.original_name ?? 'PDF'}</span>
                                </span>
                            )}
                        </a>
                        {canRemove && (
                            <button
                                type="button"
                                onClick={() => remove(item)}
                                disabled={busy}
                                aria-label={removing === item.id ? t('attach.remove_confirm') : t('attach.remove')}
                                className={`absolute -right-2 -top-2 flex size-8 items-center justify-center rounded-full border shadow-xs ${removing === item.id ? 'border-danger bg-danger text-white' : 'border-line bg-white text-ink-soft hover:text-danger'}`}
                            >
                                <Trash2 className="size-4" aria-hidden />
                            </button>
                        )}
                        {removing === item.id && <figcaption className="mt-1 text-center text-xs text-danger">{t('attach.remove_confirm')}</figcaption>}
                    </figure>
                ))}
                {canEdit && (
                    <div className="flex w-28 flex-col gap-1">
                        <Button type="button" variant="secondary" busy={busy} onClick={() => input.current?.click()} icon={<Camera className="size-5" aria-hidden />} className="h-28 w-28 flex-col">
                            {addLabel ?? t('attach.add')}
                        </Button>
                        <input ref={input} type="file" accept={imagesOnly ? 'image/*' : 'image/*,application/pdf'} capture="environment" className="hidden" aria-label={addLabel ?? t('attach.add')} onChange={(e) => chosen(e.target.files)} />
                    </div>
                )}
                {!canEdit && items.length === 0 && <p className="text-sm text-ink-soft">{t('attach.none')}</p>}
            </div>
        </div>
    );
}
