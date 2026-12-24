import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ClipboardCheck, Save } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, Button, Card, EmptyState, PageHeader, SearchBox, SelectField, Spinner, TextField } from '@/components/ui';
import { useToast } from '@/components/toast';
import { api, ApiError, newIdempotencyKey } from '@/lib/api';
import { formatExpiry, formatQty } from '@/lib/qty';
import { useIsNarrow } from '@/lib/screen';
import { productKeys, useCatalogOptions, useUnitLabel, type ProductType } from './api';

type SheetBatch = { id: number; batch_no: string | null; expiry_date: string | null; qty_sellable: number; expired: boolean };
type SheetRow = { id: number; name: string; type: ProductType; rack_location: string | null; pack_size: number; base_unit: string; pricing_unit: string; batches: SheetBatch[] };
type Typed = { packs: string; loose: string };

const useSheet = (search: string, type: string, category: string) =>
    useQuery({
        queryKey: ['stock', 'count', search, type, category],
        queryFn: () => {
            const params = new URLSearchParams();
            if (search) params.set('search', search);
            if (type) params.set('type', type);
            if (category) params.set('category_id', category);
            return api<{ data: SheetRow[]; total: number }>(`/stock/count?${params.toString()}`);
        },
    });

/** Physical stock count: type what is on the shelf per batch; differences become count corrections in one go. */
export function StockCountPage() {
    const { t, i18n } = useTranslation();
    const toast = useToast();
    const queryClient = useQueryClient();
    const unit = useUnitLabel();
    const narrow = useIsNarrow();
    const options = useCatalogOptions();
    const [search, setSearch] = useState('');
    const [type, setType] = useState('');
    const [category, setCategory] = useState('');
    const [typed, setTyped] = useState<Record<number, Typed>>({});
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const key = useRef(newIdempotencyKey());
    const sheet = useSheet(search.trim(), type, category);

    const counted = (row: SheetRow, batch: SheetBatch): number | null => {
        const v = typed[batch.id];
        if (!v || (v.packs === '' && v.loose === '')) return null;
        return (Number(v.packs) || 0) * row.pack_size + (Number(v.loose) || 0);
    };
    const set = (batchId: number, field: keyof Typed, value: string) =>
        setTyped((all) => {
            const current = all[batchId] ?? { packs: '', loose: '' };
            return { ...all, [batchId]: { ...current, [field]: value.replace(/\D/g, '').slice(0, 7) } };
        });

    const items = (sheet.data?.data ?? []).flatMap((row) => row.batches.map((batch) => ({ row, batch, counted: counted(row, batch) }))).filter((x) => x.counted !== null);
    const differences = items.filter((x) => x.counted !== x.batch.qty_sellable).length;

    async function save(event: FormEvent) {
        event.preventDefault();
        if (items.length === 0) return;
        setBusy(true);
        setError(null);
        try {
            const result = await api<{ changed: number; unchanged: number }>('/stock/count', {
                method: 'POST',
                idempotencyKey: key.current,
                body: { note: note.trim(), items: items.map((x) => ({ batch_id: x.batch.id, counted_qty: x.counted })) },
            });
            toast('success', t('count.saved', { changed: result.changed, same: result.unchanged }));
            setTyped({});
            setNote('');
            key.current = newIdempotencyKey();
            await Promise.all([queryClient.invalidateQueries({ queryKey: ['stock'] }), queryClient.invalidateQueries({ queryKey: productKeys.all })]);
        } catch (e) {
            if (e instanceof ApiError && e.status === 409 && e.code) {
                const line = typeof e.payload.line === 'number' ? items[e.payload.line] : undefined;
                setError(`${line ? `${line.row.name} ${line.batch.batch_no ?? ''}: ` : ''}${t(`errors.${e.code}`, { defaultValue: e.message })}`);
            } else if (e instanceof ApiError && e.status === 422) setError(e.first('note') ?? e.message);
            else setError(t('app.error_generic'));
        } finally {
            setBusy(false);
        }
    }

    return (
        <form onSubmit={save} className="flex flex-col gap-4" noValidate>
            <PageHeader title={t('count.title')} subtitle={t('count.intro')} />
            <div className="grid gap-3 sm:grid-cols-[1fr_12rem_14rem]">
                <SearchBox value={search} onChange={setSearch} label={t('products.search')} />
                <SelectField label={t('products.kind')} value={type} onChange={setType} options={[{ value: '', label: t('products.all_types') }, { value: 'medical', label: t('products.type.medical') }, { value: 'general', label: t('products.type.general') }]} />
                <SelectField label={t('products.category')} value={category} onChange={setCategory} options={[{ value: '', label: t('products.all_types') }, ...(options.data?.categories ?? []).map((c) => ({ value: String(c.id), label: c.name }))]} />
            </div>

            {sheet.isError && <Alert>{t('app.error_generic')}</Alert>}
            {sheet.isPending && <Spinner label={t('common.loading')} shape="page" />}
            {sheet.data && sheet.data.data.length === 0 && <EmptyState title={t('count.none')} />}
            {sheet.data && sheet.data.data.length > 0 && narrow && (
                <ul className="flex flex-col gap-2">
                    {sheet.data.data.map((row) => (
                        <li key={row.id} className="rounded-xl border border-line/70 bg-white p-3 text-sm shadow-card">
                            <p className="font-semibold">
                                {row.name}
                                {row.rack_location && <span className="ml-2 font-normal text-ink-soft">{row.rack_location}</span>}
                            </p>
                            <ul className="mt-1 divide-y divide-line">
                                {row.batches.map((batch) => {
                                    const value = counted(row, batch);
                                    const diff = value === null ? null : value - batch.qty_sellable;
                                    const label = `${row.name}${batch.batch_no ? ` ${batch.batch_no}` : ''}`;
                                    return (
                                        <li key={batch.id} className={`py-2 ${diff ? (diff < 0 ? 'bg-danger-soft/40' : 'bg-success-soft/40') : ''}`}>
                                            <span className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-ink-soft">
                                                <span>
                                                    {batch.batch_no ?? '—'}
                                                    {batch.expiry_date && <span className="ml-2">{formatExpiry(batch.expiry_date, i18n.language)}</span>}
                                                    {batch.expired && <span className="ml-2 text-danger">{t('stock.expiry.expired')}</span>}
                                                </span>
                                                <span className="whitespace-nowrap">
                                                    {t('count.in_system')}: <span className="font-medium text-ink">{formatQty(batch.qty_sellable, row.pack_size, row.base_unit, row.pricing_unit, unit)}</span>
                                                </span>
                                            </span>
                                            <span className="mt-1 flex flex-wrap items-center gap-2">
                                                {row.pack_size > 1 && (
                                                    <>
                                                        <input type="text" inputMode="numeric" aria-label={`${t('count.packs')} ${label}`} className="h-10 w-20 rounded-md border border-line px-2 text-right" value={typed[batch.id]?.packs ?? ''} onChange={(e) => set(batch.id, 'packs', e.target.value)} />
                                                        <span className="text-ink-soft">{unit(row.pricing_unit)}</span>
                                                    </>
                                                )}
                                                <input type="text" inputMode="numeric" aria-label={`${t('count.loose')} ${label}`} className="h-10 w-20 rounded-md border border-line px-2 text-right" value={typed[batch.id]?.loose ?? ''} onChange={(e) => set(batch.id, 'loose', e.target.value)} />
                                                <span className="text-ink-soft">{unit(row.base_unit)}</span>
                                                <span className={`ml-auto font-semibold whitespace-nowrap ${diff === null ? 'text-ink-soft' : diff < 0 ? 'text-danger' : diff > 0 ? 'text-success' : ''}`}>
                                                    {diff === null ? '' : diff === 0 ? t('count.matches') : `${diff > 0 ? '+' : '−'}${formatQty(Math.abs(diff), row.pack_size, row.base_unit, row.pricing_unit, unit)}`}
                                                </span>
                                            </span>
                                        </li>
                                    );
                                })}
                            </ul>
                        </li>
                    ))}
                </ul>
            )}
            {sheet.data && sheet.data.data.length > 0 && !narrow && (
                <Card className="overflow-x-auto p-0">
                    <table className="w-full min-w-[720px] text-left text-sm">
                        <thead className="border-b border-line text-ink-soft">
                            <tr>
                                <th className="px-3 py-2 font-semibold">{t('products.name')}</th>
                                <th className="px-3 py-2 font-semibold">{t('stock.batch_no')}</th>
                                <th className="px-3 py-2 text-right font-semibold">{t('count.in_system')}</th>
                                <th className="px-3 py-2 font-semibold">{t('count.counted')}</th>
                                <th className="px-3 py-2 text-right font-semibold">{t('count.difference')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line">
                            {sheet.data.data.map((row) =>
                                row.batches.map((batch, index) => {
                                    const value = counted(row, batch);
                                    const diff = value === null ? null : value - batch.qty_sellable;
                                    const label = `${row.name}${batch.batch_no ? ` ${batch.batch_no}` : ''}`;
                                    return (
                                        <tr key={batch.id} className={diff ? (diff < 0 ? 'bg-danger-soft/40' : 'bg-success-soft/40') : undefined}>
                                            <td className="px-3 py-2">
                                                {index === 0 && (
                                                    <>
                                                        <span className="font-semibold">{row.name}</span>
                                                        {row.rack_location && <span className="ml-2 text-ink-soft">{row.rack_location}</span>}
                                                    </>
                                                )}
                                            </td>
                                            <td className="px-3 py-2 text-ink-soft">
                                                {batch.batch_no ?? '—'}
                                                {batch.expiry_date && <span className="ml-2">{formatExpiry(batch.expiry_date, i18n.language)}</span>}
                                                {batch.expired && <span className="ml-2 text-danger">{t('stock.expiry.expired')}</span>}
                                            </td>
                                            <td className="px-3 py-2 text-right whitespace-nowrap">{formatQty(batch.qty_sellable, row.pack_size, row.base_unit, row.pricing_unit, unit)}</td>
                                            <td className="px-3 py-2">
                                                <span className="flex items-center gap-2">
                                                    {row.pack_size > 1 && (
                                                        <>
                                                            <input type="text" inputMode="numeric" aria-label={`${t('count.packs')} ${label}`} className="h-9 w-16 rounded-md border border-line px-2 text-right" value={typed[batch.id]?.packs ?? ''} onChange={(e) => set(batch.id, 'packs', e.target.value)} />
                                                            <span className="text-ink-soft">{unit(row.pricing_unit)}</span>
                                                        </>
                                                    )}
                                                    <input type="text" inputMode="numeric" aria-label={`${t('count.loose')} ${label}`} className="h-9 w-16 rounded-md border border-line px-2 text-right" value={typed[batch.id]?.loose ?? ''} onChange={(e) => set(batch.id, 'loose', e.target.value)} />
                                                    <span className="text-ink-soft">{unit(row.base_unit)}</span>
                                                </span>
                                            </td>
                                            <td className={`px-3 py-2 text-right font-semibold whitespace-nowrap ${diff === null ? 'text-ink-soft' : diff < 0 ? 'text-danger' : diff > 0 ? 'text-success' : ''}`}>
                                                {diff === null ? '' : diff === 0 ? t('count.matches') : `${diff > 0 ? '+' : '−'}${formatQty(Math.abs(diff), row.pack_size, row.base_unit, row.pricing_unit, unit)}`}
                                            </td>
                                        </tr>
                                    );
                                }),
                            )}
                        </tbody>
                    </table>
                </Card>
            )}

            {error && <Alert>{error}</Alert>}
            <Card className="flex flex-col gap-3 sm:flex-row sm:items-end">
                <div className="flex-1">
                    <TextField label={t('count.note')} value={note} onChange={setNote} placeholder={t('count.note_placeholder')} required />
                </div>
                <p className="text-sm text-ink-soft">{t('count.summary', { typed: items.length, differences })}</p>
                <Button type="submit" variant="success" busy={busy} disabled={items.length === 0 || note.trim().length < 3} icon={<Save className="size-5" aria-hidden />}>
                    {t('count.save')}
                </Button>
            </Card>
            <p className="flex items-center gap-2 text-sm text-ink-soft">
                <ClipboardCheck className="size-4" aria-hidden />
                {t('count.help')}
            </p>
        </form>
    );
}
