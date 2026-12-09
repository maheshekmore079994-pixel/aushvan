import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import i18n from '@/lib/i18n';
import { ToastProvider } from './toast';
import { Attachments, type Attachment } from './Attachments';

const photo = (id: number): Attachment => ({
    id, kind: 'purchase_invoice', mime: 'image/jpeg', is_image: true, size_bytes: 12000, original_name: `page${id}.jpg`,
    url: `http://localhost/api/v1/files/${id}?signature=x`, thumb_url: `http://localhost/api/v1/files/${id}?thumb=1&signature=x`, created_at: '2026-12-09T10:00:00+05:30',
});

function renderIt(items: Attachment[], canEdit = true) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <ToastProvider>
                <Attachments kind="purchase_invoice" ownerId={5} items={items} invalidate={[['purchases']]} canEdit={canEdit} />
            </ToastProvider>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    await i18n.changeLanguage('en');
});

describe('attachments', () => {
    it('uploads the chosen file as multipart with kind and owner, and removes only on the second press', async () => {
        const calls: { method: string; url: string; body: unknown }[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn(async (url: string, init: RequestInit = {}) => {
                calls.push({ method: init.method ?? 'GET', url, body: init.body });
                if (init.method === 'DELETE') return new Response(null, { status: 204 });
                return new Response(JSON.stringify(photo(9)), { status: 201 });
            }),
        );
        renderIt([photo(1), { ...photo(2), is_image: false, mime: 'application/pdf', thumb_url: null, original_name: 'invoice.pdf' }]);
        const user = userEvent.setup();

        expect(screen.getByRole('img', { name: 'page1.jpg' })).toHaveAttribute('src', expect.stringContaining('thumb=1'));
        expect(screen.getByText('invoice.pdf')).toBeInTheDocument();

        await user.upload(screen.getByLabelText('Add photo'), new File(['x'], 'bill.jpg', { type: 'image/jpeg' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'POST')).toBe(true));
        const post = calls.find((c) => c.method === 'POST')!;
        expect(post.url).toContain('/attachments');
        const body = post.body as FormData;
        expect(body.get('kind')).toBe('purchase_invoice');
        expect(body.get('owner_id')).toBe('5');
        expect((body.get('file') as File).name).toBe('bill.jpg');

        await user.click(screen.getAllByRole('button', { name: 'Remove' })[0]);
        expect(calls.some((c) => c.method === 'DELETE')).toBe(false);
        await user.click(screen.getByRole('button', { name: 'Press again to remove' }));
        await waitFor(() => expect(calls.some((c) => c.method === 'DELETE' && c.url.includes('/attachments/1'))).toBe(true));
    });

    it('shows a plain note and no buttons to someone who may only look', () => {
        vi.stubGlobal('fetch', vi.fn());
        renderIt([], false);
        expect(screen.getByText('No photo.')).toBeInTheDocument();
        expect(screen.queryByLabelText('Add photo')).toBeNull();
    });
});
