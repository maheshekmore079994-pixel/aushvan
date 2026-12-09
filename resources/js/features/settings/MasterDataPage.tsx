import { useQueryClient } from '@tanstack/react-query';
import { Pencil, Plus } from 'lucide-react';
import { useRef, useState, type FormEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, Badge, Button, Card, CheckField, Modal, PageHeader, SelectField, Spinner, TextField } from '@/components/ui';
import { useToast } from '@/components/toast';
import { productKeys } from '@/features/products/api';
import { api, ApiError, newIdempotencyKey } from '@/lib/api';
import { masterKey, useMasterLists, type CategoryScope, type MasterCategory, type MasterLists, type MasterSchedule, type MasterTaxRate, type MasterUnit, type TaxKind } from './api';

type Tab = 'categories' | 'tax_rates' | 'units' | 'drug_schedules';
const TABS: Tab[] = ['categories', 'tax_rates', 'units', 'drug_schedules'];
const SCOPES: CategoryScope[] = ['medical', 'general', 'both'];
const KINDS: TaxKind[] = ['taxable', 'nil', 'exempt', 'non_gst'];

/** The lists behind the product form. Nothing is deleted while a product uses it. */
export function MasterDataPage() {
    const { t } = useTranslation();
    const lists = useMasterLists();
    const [tab, setTab] = useState<Tab>('categories');
    const [editing, setEditing] = useState<{ tab: Tab; row: MasterLists[Tab][number] | 'new' } | null>(null);

    const rows = lists.data?.[tab] ?? [];

    return (
        <div className="flex flex-col gap-4">
            <PageHeader title={t('master.title')} subtitle={t('master.intro')}>
                <Button onClick={() => setEditing({ tab, row: 'new' })} icon={<Plus className="size-5" aria-hidden />}>
                    {t(`master.add_${tab}`)}
                </Button>
            </PageHeader>

            <div role="tablist" aria-label={t('master.title')} className="flex flex-wrap gap-2">
                {TABS.map((name) => (
                    <button
                        key={name}
                        role="tab"
                        type="button"
                        aria-selected={tab === name}
                        onClick={() => setTab(name)}
                        className={
                            tab === name
                                ? 'min-h-9 rounded-full bg-primary px-4 text-sm font-semibold text-white'
                                : 'min-h-9 rounded-full border border-line bg-white px-4 text-sm font-semibold text-ink-soft hover:bg-surface'
                        }
                    >
                        {t(`master.tab_${name}`)}
                        {lists.data && <span className="ml-1 opacity-70">{lists.data[name].length}</span>}
                    </button>
                ))}
            </div>

            {tab === 'drug_schedules' && <Alert tone="info">{t('master.schedule_help')}</Alert>}
            {lists.isError && <Alert>{t('app.error_generic')}</Alert>}
            {lists.isPending && <Spinner label={t('common.loading')} />}
            {lists.data && (
                <Card className="p-0">
                    <ul className="divide-y divide-line">
                        {rows.map((row) => (
                            <li key={row.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                                <RowSummary tab={tab} row={row} />
                                <Button variant="secondary" onClick={() => setEditing({ tab, row })} icon={<Pencil className="size-4" aria-hidden />} aria-label={`${t('common.edit')} ${'name' in row ? row.name : ''}`}>
                                    {t('common.edit')}
                                </Button>
                            </li>
                        ))}
                        {rows.length === 0 && <li className="px-4 py-6 text-center text-sm text-ink-soft">{t('master.none')}</li>}
                    </ul>
                </Card>
            )}

            <Modal open={editing !== null} onClose={() => setEditing(null)} title={editing ? (editing.row === 'new' ? t(`master.add_${editing.tab}`) : t('common.edit')) : ''} closeLabel={t('common.close')}>
                {editing?.tab === 'categories' && <CategoryForm row={editing.row === 'new' ? undefined : (editing.row as MasterCategory)} onDone={() => setEditing(null)} />}
                {editing?.tab === 'units' && <UnitForm row={editing.row === 'new' ? undefined : (editing.row as MasterUnit)} onDone={() => setEditing(null)} />}
                {editing?.tab === 'tax_rates' && <TaxRateForm row={editing.row === 'new' ? undefined : (editing.row as MasterTaxRate)} onDone={() => setEditing(null)} />}
                {editing?.tab === 'drug_schedules' && <ScheduleForm row={editing.row === 'new' ? undefined : (editing.row as MasterSchedule)} onDone={() => setEditing(null)} />}
            </Modal>
        </div>
    );
}

function RowSummary({ tab, row }: { tab: Tab; row: MasterLists[Tab][number] }) {
    const { t } = useTranslation();
    const used = <span className="text-sm text-ink-soft">{row.in_use > 0 ? t('master.in_use', { count: row.in_use }) : t('master.not_used')}</span>;
    if (tab === 'categories') {
        const c = row as MasterCategory;
        return (
            <span>
                <span className="block font-semibold">
                    {c.name}
                    {c.name_local && <span className="ml-2 font-normal text-ink-soft">{c.name_local}</span>}
                </span>
                <span className="flex flex-wrap items-center gap-2">
                    <Badge tone={c.scope === 'medical' ? 'medical' : c.scope === 'general' ? 'info' : 'neutral'}>{t(`master.scope_${c.scope}`)}</Badge>
                    {used}
                </span>
            </span>
        );
    }
    if (tab === 'units') {
        const u = row as MasterUnit;
        return (
            <span>
                <span className="block font-semibold">
                    <span className="mr-2 rounded bg-surface px-1.5 font-mono text-sm">{u.code}</span>
                    {u.name}
                    {u.name_local && <span className="ml-2 font-normal text-ink-soft">{u.name_local}</span>}
                </span>
                {used}
            </span>
        );
    }
    if (tab === 'tax_rates') {
        const r = row as MasterTaxRate;
        return (
            <span>
                <span className="block font-semibold">
                    {r.name}
                    {!r.is_active && (
                        <span className="ml-2 align-middle">
                            <Badge tone="neutral">{t('common.inactive')}</Badge>
                        </span>
                    )}
                </span>
                <span className="flex flex-wrap items-center gap-2 text-sm text-ink-soft">
                    <span>
                        {Number(r.rate_percent)}%{Number(r.cess_percent) > 0 ? ` + ${Number(r.cess_percent)}% ${t('master.cess')}` : ''} · {t(`master.kind_${r.kind}`)}
                    </span>
                    {used}
                </span>
            </span>
        );
    }
    const s = row as MasterSchedule;
    const flags = [
        s.requires_prescription && t('master.flag_requires_prescription'),
        s.requires_pharmacist && t('master.flag_requires_pharmacist'),
        s.requires_register && t('master.flag_requires_register'),
        s.keep_prescription_copy && t('master.flag_keep_prescription_copy'),
    ].filter(Boolean);
    return (
        <span>
            <span className="block font-semibold">
                <span className="mr-2 rounded bg-surface px-1.5 font-mono text-sm">{s.code}</span>
                {s.name}
                {!s.is_enabled && (
                    <span className="ml-2 align-middle">
                        <Badge tone="neutral">{t('common.inactive')}</Badge>
                    </span>
                )}
            </span>
            <span className="flex flex-wrap items-center gap-2 text-sm text-ink-soft">
                {flags.length > 0 && <span>{flags.join(' · ')}</span>}
                {used}
            </span>
        </span>
    );
}

/** Shared save / remove plumbing for the four small forms. */
function useMasterForm(onDone: () => void) {
    const { t } = useTranslation();
    const toast = useToast();
    const queryClient = useQueryClient();
    const key = useRef(newIdempotencyKey());
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<unknown>(null);
    const field = (k: string) => (error instanceof ApiError ? error.first(k) : undefined);

    async function run(request: () => Promise<unknown>, message: string) {
        setBusy(true);
        setError(null);
        try {
            await request();
            await Promise.all([queryClient.invalidateQueries({ queryKey: masterKey }), queryClient.invalidateQueries({ queryKey: productKeys.options })]);
            toast('success', message);
            onDone();
        } catch (e) {
            setError(e);
        } finally {
            setBusy(false);
        }
    }

    const save = (path: string, body: unknown, isNew: boolean) =>
        run(() => (isNew ? api(path, { method: 'POST', body, idempotencyKey: key.current }) : api(path, { method: 'PUT', body })), t('common.saved'));
    const remove = (path: string) => run(() => api(path, { method: 'DELETE' }), t('master.removed'));

    let message: string | null = null;
    if (error instanceof ApiError && error.status !== 422) message = error.code ? t(`errors.${error.code}`, { ...(error.payload ?? {}), defaultValue: error.message }) : error.message;
    else if (error && !(error instanceof ApiError)) message = t('app.error_generic');

    return { busy, field, save, remove, message };
}

function FormFooter({ busy, onDone, onRemove, removeLabel, children }: { busy: boolean; onDone: () => void; onRemove?: () => void; removeLabel?: string; children?: ReactNode }) {
    const { t } = useTranslation();
    const [sure, setSure] = useState(false);
    return (
        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-4">
            <span>
                {onRemove && !sure && (
                    <Button variant="ghost" onClick={() => setSure(true)} disabled={busy}>
                        {t('master.remove')}
                    </Button>
                )}
                {onRemove && sure && (
                    <Button variant="danger" onClick={onRemove} busy={busy}>
                        {removeLabel}
                    </Button>
                )}
                {children}
            </span>
            <span className="flex gap-3">
                <Button variant="secondary" onClick={onDone} disabled={busy}>
                    {t('common.cancel')}
                </Button>
                <Button type="submit" variant="success" busy={busy}>
                    {t('common.save')}
                </Button>
            </span>
        </div>
    );
}

function CategoryForm({ row, onDone }: { row?: MasterCategory; onDone: () => void }) {
    const { t } = useTranslation();
    const f = useMasterForm(onDone);
    const [form, setForm] = useState({ name: row?.name ?? '', name_local: row?.name_local ?? '', scope: row?.scope ?? 'both' });

    function submit(event: FormEvent) {
        event.preventDefault();
        void f.save(row ? `/master/categories/${row.id}` : '/master/categories', { name: form.name.trim(), name_local: form.name_local.trim() || null, scope: form.scope }, !row);
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
            {f.message && <Alert>{f.message}</Alert>}
            <TextField label={t('customers.name')} value={form.name} onChange={(v) => setForm((s) => ({ ...s, name: v }))} error={f.field('name')} autoFocus required />
            <TextField label={t('master.name_local')} value={form.name_local} onChange={(v) => setForm((s) => ({ ...s, name_local: v }))} error={f.field('name_local')} optional={t('common.optional')} />
            <SelectField label={t('master.scope')} value={form.scope} onChange={(v) => setForm((s) => ({ ...s, scope: v as CategoryScope }))} options={SCOPES.map((s) => ({ value: s, label: t(`master.scope_${s}`) }))} help={t('master.scope_help')} />
            <FormFooter busy={f.busy} onDone={onDone} onRemove={row && row.in_use === 0 ? () => void f.remove(`/master/categories/${row.id}`) : undefined} removeLabel={t('master.remove_sure', { name: row?.name })}>
                {row && row.in_use > 0 && <span className="text-sm text-ink-soft">{t('master.in_use_keep', { count: row.in_use })}</span>}
            </FormFooter>
        </form>
    );
}

function UnitForm({ row, onDone }: { row?: MasterUnit; onDone: () => void }) {
    const { t } = useTranslation();
    const f = useMasterForm(onDone);
    const [form, setForm] = useState({ code: row?.code ?? '', name: row?.name ?? '', name_local: row?.name_local ?? '' });
    const frozen = (row?.in_use ?? 0) > 0;

    function submit(event: FormEvent) {
        event.preventDefault();
        void f.save(row ? `/master/units/${row.id}` : '/master/units', { code: form.code.trim().toUpperCase(), name: form.name.trim(), name_local: form.name_local.trim() || null }, !row);
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
            {f.message && <Alert>{f.message}</Alert>}
            <TextField label={t('master.code')} value={form.code} onChange={(v) => setForm((s) => ({ ...s, code: v.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 10) }))} error={f.field('code')} help={frozen ? t('master.code_frozen') : t('master.code_help')} disabled={frozen} autoFocus={!row} required />
            <TextField label={t('customers.name')} value={form.name} onChange={(v) => setForm((s) => ({ ...s, name: v }))} error={f.field('name')} autoFocus={!!row} required />
            <TextField label={t('master.name_local')} value={form.name_local} onChange={(v) => setForm((s) => ({ ...s, name_local: v }))} error={f.field('name_local')} optional={t('common.optional')} />
            <FormFooter busy={f.busy} onDone={onDone} onRemove={row && row.in_use === 0 ? () => void f.remove(`/master/units/${row.id}`) : undefined} removeLabel={t('master.remove_sure', { name: row?.name })}>
                {frozen && <span className="text-sm text-ink-soft">{t('master.in_use_keep', { count: row?.in_use })}</span>}
            </FormFooter>
        </form>
    );
}

function TaxRateForm({ row, onDone }: { row?: MasterTaxRate; onDone: () => void }) {
    const { t } = useTranslation();
    const f = useMasterForm(onDone);
    const [form, setForm] = useState({
        name: row?.name ?? '',
        rate_percent: row ? String(Number(row.rate_percent)) : '',
        cess_percent: row && Number(row.cess_percent) > 0 ? String(Number(row.cess_percent)) : '',
        kind: row?.kind ?? 'taxable',
        is_active: row?.is_active ?? true,
    });

    function submit(event: FormEvent) {
        event.preventDefault();
        void f.save(
            row ? `/master/tax-rates/${row.id}` : '/master/tax-rates',
            { name: form.name.trim(), rate_percent: form.rate_percent.trim() || '0', cess_percent: form.cess_percent.trim() || '0', kind: form.kind, is_active: form.is_active },
            !row,
        );
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
            {f.message && <Alert>{f.message}</Alert>}
            <TextField label={t('customers.name')} value={form.name} onChange={(v) => setForm((s) => ({ ...s, name: v }))} error={f.field('name')} autoFocus required placeholder="GST 12%" />
            <SelectField label={t('master.kind')} value={form.kind} onChange={(v) => setForm((s) => ({ ...s, kind: v as TaxKind, rate_percent: v === 'taxable' ? s.rate_percent : '0', cess_percent: v === 'taxable' ? s.cess_percent : '' }))} options={KINDS.map((k) => ({ value: k, label: t(`master.kind_${k}`) }))} />
            <div className="grid gap-4 sm:grid-cols-2">
                <TextField label={t('master.rate')} value={form.rate_percent} onChange={(v) => setForm((s) => ({ ...s, rate_percent: v.replace(/[^0-9.]/g, '') }))} error={f.field('rate_percent')} inputMode="decimal" disabled={form.kind !== 'taxable'} help={row && row.in_use > 0 ? t('master.rate_help') : undefined} required />
                <TextField label={t('master.cess')} value={form.cess_percent} onChange={(v) => setForm((s) => ({ ...s, cess_percent: v.replace(/[^0-9.]/g, '') }))} error={f.field('cess_percent')} inputMode="decimal" disabled={form.kind !== 'taxable'} optional={t('common.optional')} />
            </div>
            {row && <CheckField label={t('master.rate_active')} checked={form.is_active} onChange={(v) => setForm((s) => ({ ...s, is_active: v }))} help={t('master.rate_active_help')} />}
            <FormFooter busy={f.busy} onDone={onDone}>{row && row.in_use > 0 && <span className="text-sm text-ink-soft">{t('master.in_use', { count: row.in_use })}</span>}</FormFooter>
        </form>
    );
}

const FLAGS = ['requires_prescription', 'requires_pharmacist', 'requires_register', 'keep_prescription_copy'] as const;

function ScheduleForm({ row, onDone }: { row?: MasterSchedule; onDone: () => void }) {
    const { t } = useTranslation();
    const f = useMasterForm(onDone);
    const [form, setForm] = useState({
        code: row?.code ?? '',
        name: row?.name ?? '',
        requires_prescription: row?.requires_prescription ?? false,
        requires_pharmacist: row?.requires_pharmacist ?? false,
        requires_register: row?.requires_register ?? false,
        keep_prescription_copy: row?.keep_prescription_copy ?? false,
        register_retention_years: String(row?.register_retention_years ?? 2),
        warning_text: row?.warning_text ?? '',
        is_enabled: row?.is_enabled ?? true,
    });
    const frozen = (row?.in_use ?? 0) > 0;

    function submit(event: FormEvent) {
        event.preventDefault();
        void f.save(
            row ? `/master/schedules/${row.id}` : '/master/schedules',
            {
                code: form.code.trim().toUpperCase(),
                name: form.name.trim(),
                requires_prescription: form.requires_prescription,
                requires_prescriber: form.requires_prescription,
                requires_patient: form.requires_prescription,
                requires_pharmacist: form.requires_pharmacist,
                requires_register: form.requires_register,
                keep_prescription_copy: form.keep_prescription_copy,
                register_retention_years: Number(form.register_retention_years) || 2,
                warning_text: form.warning_text.trim() || null,
                is_enabled: form.is_enabled,
            },
            !row,
        );
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
            {f.message && <Alert>{f.message}</Alert>}
            <div className="grid gap-4 sm:grid-cols-[8rem_1fr]">
                <TextField label={t('master.code')} value={form.code} onChange={(v) => setForm((s) => ({ ...s, code: v.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 10) }))} error={f.field('code')} disabled={frozen} help={frozen ? t('master.code_frozen') : undefined} autoFocus={!row} required />
                <TextField label={t('customers.name')} value={form.name} onChange={(v) => setForm((s) => ({ ...s, name: v }))} error={f.field('name')} autoFocus={!!row} required />
            </div>
            <div className="grid gap-2 sm:grid-cols-2">
                {FLAGS.map((flag) => (
                    <CheckField key={flag} label={t(`master.flag_${flag}`)} checked={form[flag]} onChange={(v) => setForm((s) => ({ ...s, [flag]: v }))} />
                ))}
            </div>
            <p className="text-sm text-ink-soft">{t('master.prescription_implies')}</p>
            <div className="grid gap-4 sm:grid-cols-2">
                <TextField label={t('master.retention_years')} value={form.register_retention_years} onChange={(v) => setForm((s) => ({ ...s, register_retention_years: v.replace(/\D/g, '').slice(0, 2) }))} error={f.field('register_retention_years')} inputMode="numeric" disabled={!form.requires_register} />
                <TextField label={t('master.warning_text')} value={form.warning_text} onChange={(v) => setForm((s) => ({ ...s, warning_text: v }))} error={f.field('warning_text')} optional={t('common.optional')} maxLength={300} />
            </div>
            <CheckField label={t('master.schedule_enabled')} checked={form.is_enabled} onChange={(v) => setForm((s) => ({ ...s, is_enabled: v }))} help={t('master.schedule_enabled_help')} />
            <FormFooter busy={f.busy} onDone={onDone}>{frozen && <span className="text-sm text-ink-soft">{t('master.in_use', { count: row?.in_use })}</span>}</FormFooter>
        </form>
    );
}
