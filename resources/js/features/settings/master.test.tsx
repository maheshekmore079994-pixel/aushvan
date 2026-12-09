import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router-dom';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { App } from '@/app';
import { ToastProvider } from '@/components/toast';
import i18n from '@/lib/i18n';
import type { MasterLists } from './api';

type Call = { method: string; path: string; body: any };
type Handler = (call: Call) => { status: number; body?: unknown };

function mockServer(routes: Record<string, Handler>) {
    const calls: Call[] = [];
    vi.stubGlobal(
        'fetch',
        vi.fn(async (url: string, init: RequestInit = {}) => {
            const path = url.replace('/api/v1', '');
            const call: Call = { method: init.method ?? 'GET', path, body: init.body ? JSON.parse(init.body as string) : undefined };
            calls.push(call);
            const handler = routes[`${call.method} ${path.split('?')[0]}`];
            if (!handler) throw new Error(`Unexpected request: ${call.method} ${path}`);
            const result = handler(call);
            return new Response(result.status === 204 ? null : JSON.stringify(result.body), { status: result.status });
        }),
    );
    return calls;
}
const ok = (body: unknown) => () => ({ status: 200, body });

const owner = {
    id: 1, name: 'Rajesh More', username: 'owner', locale: 'en', is_pharmacist: false, roles: ['owner'],
    permissions: ['sales.create', 'settings.manage', 'products.manage'], store: { id: 1, name: 'Jay Mahakali Medical', village: 'Khadavli' },
};

const lists = (): MasterLists => ({
    categories: [
        { id: 1, name: 'Tablets & Capsules', name_local: 'गोळ्या', scope: 'medical', in_use: 12 },
        { id: 2, name: 'Stationery', name_local: null, scope: 'general', in_use: 0 },
    ],
    units: [
        { id: 1, code: 'TAB', name: 'Tablet', name_local: 'गोळी', in_use: 9 },
        { id: 2, code: 'KG', name: 'Kilogram', name_local: null, in_use: 0 },
    ],
    tax_rates: [
        { id: 1, name: 'GST 5%', rate_percent: '5.00', cess_percent: '0.00', kind: 'taxable', is_active: true, in_use: 7 },
        { id: 2, name: 'GST 40%', rate_percent: '40.00', cess_percent: '0.00', kind: 'taxable', is_active: false, in_use: 0 },
    ],
    drug_schedules: [
        {
            id: 1, code: 'H', name: 'Schedule H', requires_prescription: true, requires_prescriber: true, requires_patient: true, requires_pharmacist: true,
            requires_register: false, keep_prescription_copy: false, register_retention_years: 2, warning_text: 'Prescription only.', is_enabled: true, in_use: 3,
        },
        {
            id: 2, code: 'X', name: 'Schedule X', requires_prescription: true, requires_prescriber: true, requires_patient: true, requires_pharmacist: true,
            requires_register: true, keep_prescription_copy: true, register_retention_years: 2, warning_text: null, is_enabled: false, in_use: 0,
        },
    ],
});

const base = (): Record<string, Handler> => ({
    'GET /app/status': ok({ needs_setup: false, languages: ['en', 'mr', 'hi'] }),
    'GET /auth/me': ok(owner),
    'GET /master': ok(lists()),
});

function renderApp(path: string) {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(
        <QueryClientProvider client={client}>
            <ToastProvider>
                <MemoryRouter initialEntries={[path]}>
                    <App />
                </MemoryRouter>
            </ToastProvider>
        </QueryClientProvider>,
    );
}

beforeEach(async () => {
    vi.unstubAllGlobals();
    localStorage.clear();
    await i18n.changeLanguage('en');
});

describe('lists screen', () => {
    it('shows the four lists with use counts and adds a category', async () => {
        const user = userEvent.setup();
        const calls = mockServer({
            ...base(),
            'POST /master/categories': (call) => ({ status: 201, body: { id: 3, ...call.body, in_use: 0 } }),
        });
        renderApp('/settings/lists');

        expect(await screen.findByRole('heading', { name: 'Lists' })).toBeInTheDocument();
        expect(await screen.findByText(/Tablets & Capsules/)).toBeInTheDocument();
        expect(screen.getByText('Used by 12 products')).toBeInTheDocument();
        expect(screen.getByText('Not used yet')).toBeInTheDocument();

        await user.click(screen.getByRole('tab', { name: /GST rates/ }));
        expect(screen.getByText('GST 40%')).toBeInTheDocument();
        expect(screen.getByText('Switched off')).toBeInTheDocument();
        expect(screen.getByText(/5% · Taxable/)).toBeInTheDocument();

        await user.click(screen.getByRole('tab', { name: /Drug schedules/ }));
        expect(screen.getByText('Schedule X')).toBeInTheDocument();
        expect(screen.getByText(/Needs a prescription · Pharmacist must check the bill · Entry in a register/)).toBeInTheDocument();

        await user.click(screen.getByRole('tab', { name: /Categories/ }));
        await user.click(screen.getByRole('button', { name: 'Add category' }));
        const dialog = await screen.findByRole('dialog');
        await user.type(within(dialog).getByLabelText('Name'), 'Ayurvedic');
        await user.selectOptions(within(dialog).getByLabelText('Shown for'), 'medical');
        await user.click(within(dialog).getByRole('button', { name: 'Save' }));

        await waitFor(() => expect(calls.find((c) => c.method === 'POST')?.body).toEqual({ name: 'Ayurvedic', name_local: null, scope: 'medical' }));
        expect(await screen.findByText('Saved')).toBeInTheDocument();
        // The lists are re-read after a change.
        expect(calls.filter((c) => c.path === '/master')).toHaveLength(2);
    });

    it('freezes the code of a unit in use, removes an unused one after a second click, and explains a refusal', async () => {
        const user = userEvent.setup();
        let kgDeletes = 0;
        mockServer({
            ...base(),
            'DELETE /master/units/2': () => {
                kgDeletes++;
                return kgDeletes === 1 ? { status: 409, body: { code: 'in_use', message: 'Products use this entry.', count: 2 } } : { status: 204 };
            },
        });
        renderApp('/settings/lists');
        await screen.findByRole('heading', { name: 'Lists' });
        await user.click(screen.getByRole('tab', { name: /Units/ }));

        await user.click(screen.getByRole('button', { name: 'Edit Tablet' }));
        let dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByLabelText('Code')).toBeDisabled();
        expect(within(dialog).getByText('9 products use this; it can be renamed but not removed.')).toBeInTheDocument();
        expect(within(dialog).queryByRole('button', { name: 'Remove' })).not.toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Cancel' }));

        await user.click(screen.getByRole('button', { name: 'Edit Kilogram' }));
        dialog = await screen.findByRole('dialog');
        expect(within(dialog).getByLabelText('Code')).toBeEnabled();
        await user.click(within(dialog).getByRole('button', { name: 'Remove' }));
        await user.click(within(dialog).getByRole('button', { name: 'Remove Kilogram?' }));
        // The server said no (another counter just used it): the reason is shown in words.
        expect(await within(dialog).findByText('This entry is used by 2 products and cannot be removed.')).toBeInTheDocument();
        await user.click(within(dialog).getByRole('button', { name: 'Remove Kilogram?' }));
        expect(await screen.findByText('Removed')).toBeInTheDocument();
        expect(kgDeletes).toBe(2);
    });

    it('is not offered without the settings permission', async () => {
        mockServer({ ...base(), 'GET /auth/me': ok({ ...owner, roles: ['cashier'], permissions: ['sales.create'] }), 'GET /dashboard': ok({ today: '2026-12-09', mine: { bills: 0, sales_paise: 0, udhar_paise: 0 }, udhar: { total_paise: 0, customers: 0, top: [] }, low_stock: [], expiring: [], recent_bills: [] }) });
        renderApp('/settings/lists');
        await waitFor(() => expect(screen.queryByRole('heading', { name: 'Lists' })).not.toBeInTheDocument());
        expect(screen.queryByRole('link', { name: 'Lists' })).not.toBeInTheDocument();
    });
});
