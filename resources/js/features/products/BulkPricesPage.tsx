import { useQuery, useQueryClient } from '@tanstack/react-query';
import { IndianRupee, Save } from 'lucide-react';
import { useRef, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, Button, Card, CheckField, EmptyState, PageHeader, SearchBox, SelectField, Spinner, TextField } from '@/components/ui';
import { useToast } from '@/components/toast';
import { api, ApiError, newIdempotencyKey } from '@/lib/api';
import { formatMoney, parseRupees } from '@/lib/money';
import { productKeys, useCatalogOptions, useUnitLabel, type ProductType } from './api';

type PriceRow = {
    id: number;
    name: string;
    type: ProductType;
    sku: string;
    version: number;
    pricing_unit: string;
    mrp_paise: number;
    selling_price_paise: number;
    stock_qty: number;
    batch_count: number;
    batch_price_min_paise: number | null;
    batch_price_max_paise: number | null;
};
type Typed = { mrp: string; selling: string };

const rupees = (paise: number) => (paise > 0 ? (paise % 100 === 0 ? String(paise / 100) : (paise / 100).toFixed(2)) : '');

const usePriceSheet = (search: string, type: string, category: string) =>
    useQuery({
        queryKey: ['products', 'prices', search, type, category],
        queryFn: () => {
            const params = new URLSearchParams();
            if (search) params.set('search', search);
            if (type) params.set('type', type);
            if (category) params.set('category_id', category);
            return api<{ data: PriceRow[]; total: number }>(`/products/prices?${params.toString()}`);
        },
    });

/** Bulk price update: type new MRP / selling prices, or raise every shown selling price by a percentage; one save. */
export function BulkPricesPage() {
    const { t } = useTranslation();
    const toast = useToast();
    const queryClient = useQueryClient();
    const unit = useUnitLabel();
    const options = useCatalogOptions();
    const [search, setSearch] = useState('');
    const [type, setType] = useState('');
    const [category, setCategory] = useState('');
    const [typed, setTyped] = useState<Record<number, Typed>>({});
    const [percent, setPercent] = useState('');
    const [applyToStock, setApplyToStock] = useState(true);
    const [note, setNote] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const key = useRef(newIdempotencyKey());
    const sheet = usePriceSheet(search.trim(), type, category);
    const rows = sheet.data?.data ?? [];

    const set = (id: number, field: keyof Typed, value: string) =>
        setTyped((all) => {
            const current = all[id] ?? { mrp: '', selling: '' };
            return { ...all, [id]: { ...current, [field]: value.replace(/[^\d.]/g, '').slice(0, 10) } };
        });

    /** The paise a row will be saved with: typed text when present (null = bad number), else the current price. */
    const newPrice = (row: PriceRow, field: keyof Typed): number | null => {
        const text = typed[row.id]?.[field] ?? '';
        if (text === '') return field === 'mrp' ? row.mrp_paise : row.selling_price_paise;
        return parseRupees(text);
    };

    /** A row is bad when a typed price is not a number or the selling price is above the MRP. */
    const isBad = (mrp: number | null, selling: number | null) => mrp === null || selling === null || (mrp > 0 && selling > mrp);
    const priced = rows.map((row) => ({ row, mrp: newPrice(row, 'mrp'), selling: newPrice(row, 'selling') }));
    const changes = priced.filter((x) => !isBad(x.mrp, x.selling) && (x.mrp !== x.row.mrp_paise || x.selling !== x.row.selling_price_paise)) as { row: PriceRow; mrp: number; selling: number }[];
    const invalid = priced.some((x) => isBad(x.mrp, x.selling));

    /** Raise (or lower) every shown selling price by the typed percentage, rounded to the rupee, never above the MRP. */
    function applyPercent() {
        const pct = Number(percent);
        if (!percent || Number.isNaN(pct)) return;
        setTyped((all) => {
            const next = { ...all };
            for (const row of rows) {
                let paise = Math.round((row.selling_price_paise * (1 + pct / 100)) / 100) * 100;
                if (row.mrp_paise > 0 && paise > row.mrp_paise) paise = row.mrp_paise;
                if (paise < 100) paise = row.selling_price_paise;
                next[row.id] = { mrp: all[row.id]?.mrp ?? '', selling: rupees(paise) };
            }
            return next;
        });
    }

    function sellingToMrp() {
        setTyped((all) => {
            const next = { ...all };
            for (const row of rows) if (row.mrp_paise > 0) next[row.id] = { mrp: all[row.id]?.mrp ?? '', selling: rupees(row.mrp_paise) };
            return next;
        });
    }

    async function save(event: FormEvent) {
        event.preventDefault();
        if (changes.length === 0 || invalid) return;
        setBusy(true);
        setError(null);
        try {
            const result = await api<{ updated: number; unchanged: number; batches_updated: number }>('/products/prices', {
                method: 'POST',
                idempotencyKey: key.current,
                body: {
                    note: note.trim() || null,
                    apply_to_stock: applyToStock,
                    items: changes.map((x) => ({ id: x.row.id, version: x.row.version, mrp_paise: x.mrp, selling_price_paise: x.selling })),
                },
            });
            toast('success', t('prices.saved', { count: result.updated, batches: result.batches_updated }));
            setTyped({});
            setPercent('');
            setNote('');
            key.current = newIdempotencyKey();
            await queryClient.invalidateQueries({ queryKey: productKeys.all });
        } catch (e) {
            if (e instanceof ApiError && e.status === 409 && e.code) {
                const line = typeof e.payload.line === 'number' ? changes[e.payload.line] : undefined;
                setError(`${line ? `${line.row.name}: ` : ''}${t(`errors.${e.code}`, { defaultValue: e.message })}`);
                if (e.code === 'stale_version') await queryClient.invalidateQueries({ queryKey: productKeys.all });
            } else if (e instanceof ApiError && e.status === 422) setError(e.message);
            else setError(t('app.error_generic'));
        } finally {
            setBusy(false);
        }
    }

    return (
        <form onSubmit={save} className="flex flex-col gap-4" noValidate>
            <PageHeader title={t('prices.title')} subtitle={t('prices.intro')} />
            <div className="grid gap-3 sm:grid-cols-[1fr_12rem_14rem]">
                <SearchBox value={search} onChange={setSearch} label={t('products.search')} />
                <SelectField label={t('products.type')} value={type} onChange={setType} options={[{ value: '', label: t('products.all_types') }, { value: 'medical', label: t('products.type.medical') }, { value: 'general', label: t('products.type.general') }]} />
                <SelectField label={t('products.category')} value={category} onChange={setCategory} options={[{ value: '', label: t('products.all_types') }, ...(options.data?.categories ?? []).map((c) => ({ value: String(c.id), label: c.name }))]} />
            </div>

            {rows.length > 0 && (
                <Card className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div className="w-40">
                        <TextField label={t('prices.percent')} value={percent} onChange={(v) => setPercent(v.replace(/[^\d.-]/g, '').slice(0, 6))} inputMode="decimal" placeholder="5" />
                    </div>
                    <Button type="button" variant="secondary" onClick={applyPercent} disabled={!percent}>
                        {t('prices.apply_percent', { count: rows.length })}
                    </Button>
                    <Button type="button" variant="secondary" onClick={sellingToMrp}>
                        {t('prices.selling_to_mrp')}
                    </Button>
                    {Object.keys(typed).length > 0 && (
                        <Button type="button" variant="ghost" onClick={() => setTyped({})}>
                            {t('prices.clear')}
                        </Button>
                    )}
                </Card>
            )}

            {sheet.isError && <Alert>{t('app.error_generic')}</Alert>}
            {sheet.isPending && <Spinner label={t('common.loading')} shape="page" />}
            {sheet.data && rows.length === 0 && <EmptyState title={t('count.none')} />}
            {rows.length > 0 && (
                <Card className="overflow-x-auto p-0">
                    <table className="w-full min-w-[760px] text-left text-sm">
                        <thead className="border-b border-line text-ink-soft">
                            <tr>
                                <th className="px-3 py-2 font-semibold">{t('products.name')}</th>
                                <th className="px-3 py-2 text-right font-semibold">{t('prices.mrp')}</th>
                                <th className="px-3 py-2 text-right font-semibold">{t('prices.selling')}</th>
                                <th className="px-3 py-2 font-semibold">{t('prices.new_mrp')}</th>
                                <th className="px-3 py-2 font-semibold">{t('prices.new_selling')}</th>
                                <th className="px-3 py-2 text-right font-semibold">{t('prices.batches_in_stock')}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-line">
                            {rows.map((row) => {
                                const mrp = newPrice(row, 'mrp');
                                const selling = newPrice(row, 'selling');
                                const bad = isBad(mrp, selling);
                                const changed = !bad && (mrp !== row.mrp_paise || selling !== row.selling_price_paise);
                                return (
                                    <tr key={row.id} className={bad ? 'bg-danger-soft/40' : changed ? 'bg-success-soft/40' : undefined}>
                                        <td className="px-3 py-2">
                                            <span className="font-semibold">{row.name}</span>
                                            <span className="ml-2 text-ink-soft">/ {unit(row.pricing_unit, 1)}</span>
                                        </td>
                                        <td className="px-3 py-2 text-right whitespace-nowrap">{row.mrp_paise > 0 ? formatMoney(row.mrp_paise) : '—'}</td>
                                        <td className="px-3 py-2 text-right whitespace-nowrap">{formatMoney(row.selling_price_paise)}</td>
                                        <td className="px-3 py-2">
                                            <input type="text" inputMode="decimal" aria-label={`${t('prices.new_mrp')} ${row.name}`} className="h-9 w-24 rounded-md border border-line px-2 text-right" placeholder={rupees(row.mrp_paise)} value={typed[row.id]?.mrp ?? ''} onChange={(e) => set(row.id, 'mrp', e.target.value)} />
                                        </td>
                                        <td className="px-3 py-2">
                                            <input type="text" inputMode="decimal" aria-label={`${t('prices.new_selling')} ${row.name}`} className={`h-9 w-24 rounded-md border px-2 text-right ${bad ? 'border-danger' : 'border-line'}`} placeholder={rupees(row.selling_price_paise)} value={typed[row.id]?.selling ?? ''} onChange={(e) => set(row.id, 'selling', e.target.value)} />
                                            {bad && <span className="ml-2 text-xs text-danger">{selling === null || mrp === null ? t('prices.bad_number') : t('errors.price_above_mrp')}</span>}
                                        </td>
                                        <td className="px-3 py-2 text-right text-ink-soft whitespace-nowrap">
                                            {row.batch_count === 0
                                                ? t('prices.no_batches')
                                                : row.batch_price_min_paise === row.batch_price_max_paise
                                                  ? t('prices.batch_prices_one', { count: row.batch_count, price: formatMoney(row.batch_price_min_paise ?? 0) })
                                                  : t('prices.batch_prices_range', { count: row.batch_count, min: formatMoney(row.batch_price_min_paise ?? 0), max: formatMoney(row.batch_price_max_paise ?? 0) })}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </Card>
            )}

            {error && <Alert>{error}</Alert>}
            <Card className="flex flex-col gap-3">
                <CheckField label={t('prices.apply_to_stock')} help={t('prices.apply_to_stock_help')} checked={applyToStock} onChange={setApplyToStock} />
                <div className="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div className="flex-1">
                        <TextField label={t('prices.note')} value={note} onChange={setNote} optional={t('common.optional')} placeholder={t('prices.note_placeholder')} />
                    </div>
                    <p className="text-sm text-ink-soft">{t('prices.summary', { count: changes.length })}</p>
                    <Button type="submit" variant="success" busy={busy} disabled={changes.length === 0 || invalid} icon={<Save className="size-5" aria-hidden />}>
                        {t('prices.save')}
                    </Button>
                </div>
            </Card>
            <p className="flex items-center gap-2 text-sm text-ink-soft">
                <IndianRupee className="size-4" aria-hidden />
                {t('prices.help')}
            </p>
        </form>
    );
}
