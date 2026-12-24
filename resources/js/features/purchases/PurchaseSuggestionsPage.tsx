import { ArrowLeft, ShoppingBag } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate } from 'react-router-dom';
import { Alert, Button, Card, EmptyState, PageHeader, Spinner } from '@/components/ui';
import { useToast } from '@/components/toast';
import { useUnitLabel } from '@/features/products/api';
import { todayIso } from '@/lib/dates';
import { formatMoney } from '@/lib/money';
import { formatQty } from '@/lib/qty';
import { PURCHASE_DRAFT_KEY, useSuggestions, type DraftLine, type SuggestedLine, type SuggestionGroup } from './api';

/** What to order (F9): low and out-of-stock products by last supplier; one click starts a purchase draft. */
export function PurchaseSuggestionsPage() {
    const { t, i18n } = useTranslation();
    const toast = useToast();
    const navigate = useNavigate();
    const unit = useUnitLabel();
    const suggestions = useSuggestions();
    const [qty, setQty] = useState<Record<number, string>>({});

    const quantity = (line: SuggestedLine) => qty[line.id] ?? String(line.suggested_qty);
    const day = (iso: string) => new Date(`${iso}T00:00:00`).toLocaleDateString(`${i18n.language}-IN-u-nu-latn`, { dateStyle: 'medium' });

    function start(group: SuggestionGroup) {
        const lines: DraftLine[] = group.lines
            .filter((line) => /^\d+$/.test(quantity(line)) && Number(quantity(line)) > 0)
            .map((line) => ({
                key: `${line.id}-${Date.now()}-${Math.random().toString(36).slice(2, 6)}`,
                product_id: line.id,
                product_name: line.name,
                tracks_batch: line.tracks_batch,
                tracks_expiry: line.tracks_expiry,
                pack_size: line.pack_size,
                base_unit: line.base_unit,
                pricing_unit: line.pricing_unit,
                unit: 'pack',
                qty: quantity(line),
                free_qty: '',
                rate: line.last_rate_paise === null ? '' : (line.last_rate_paise / 100).toFixed(2).replace(/\.00$/, ''),
                discount: '',
                batch_no: '',
                expiry_month: '',
                mrp: (line.mrp_paise / 100).toFixed(2).replace(/\.00$/, ''),
            }));
        if (lines.length === 0) return;
        const today = todayIso();
        const header = { supplier_id: group.supplier?.id ?? null, supplier_invoice_no: '', invoice_date: '', received_date: today, due_date: '', other_charges: '', invoice_total: '', notes: '' };
        try {
            localStorage.setItem(PURCHASE_DRAFT_KEY, JSON.stringify({ header, lines }));
        } catch {
            toast('error', t('app.error_generic'));
            return;
        }
        toast('success', t('purchases.draft_started', { count: lines.length }));
        navigate('/purchases/new');
    }

    return (
        <div className="flex flex-col gap-4">
            <Link to="/purchases" className="inline-flex min-h-9 items-center gap-1 self-start rounded-md pr-2 font-semibold text-primary hover:bg-primary-soft">
                <ArrowLeft className="size-5" aria-hidden />
                {t('nav.purchases')}
            </Link>
            <PageHeader title={t('purchases.suggest')} subtitle={t('purchases.suggest_intro')} />

            {suggestions.isError && <Alert>{t('app.error_generic')}</Alert>}
            {suggestions.isPending && <Spinner label={t('common.loading')} shape="page" />}
            {suggestions.data && suggestions.data.groups.length === 0 && (
                <EmptyState title={t('purchases.suggest_none')} mood="happy">
                    <p>{t('purchases.suggest_none_help')}</p>
                </EmptyState>
            )}
            {suggestions.data?.groups.map((group) => (
                <Card key={group.supplier?.id ?? 0} className="p-0">
                    <div className="flex flex-wrap items-center justify-between gap-3 border-b border-line px-4 py-3">
                        <div>
                            <h2 className="font-semibold">{group.supplier?.name ?? t('purchases.no_supplier')}</h2>
                            {!group.supplier && <p className="text-sm text-ink-soft">{t('purchases.no_supplier_help')}</p>}
                        </div>
                        <Button onClick={() => start(group)} icon={<ShoppingBag className="size-5" aria-hidden />} aria-label={`${t('purchases.start_draft')} ${group.supplier?.name ?? t('purchases.no_supplier')}`}>
                            {t('purchases.start_draft')}
                        </Button>
                    </div>
                    <ul className="divide-y divide-line">
                        {group.lines.map((line) => (
                            <li key={line.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-2.5">
                                <div className="min-w-0">
                                    <p className="font-semibold">{line.name}</p>
                                    <p className="text-sm text-ink-soft">
                                        {t('purchases.stock_line', {
                                            stock: formatQty(line.stock_qty, line.pack_size, line.base_unit, line.pricing_unit, unit),
                                            min: formatQty(line.min_stock_qty, line.pack_size, line.base_unit, line.pricing_unit, unit),
                                        })}
                                        {line.last_rate_paise !== null && line.last_purchased_on && (
                                            <> · {t('purchases.last_rate', { rate: formatMoney(line.last_rate_paise), unit: unit(line.pricing_unit, 1), date: day(line.last_purchased_on) })}</>
                                        )}
                                    </p>
                                </div>
                                <label className="flex items-center gap-2 text-sm">
                                    <span className="text-ink-soft">{t('purchases.order_qty')}</span>
                                    <input
                                        type="text"
                                        inputMode="numeric"
                                        aria-label={`${t('purchases.order_qty')} ${line.name}`}
                                        className="h-9.5 w-20 rounded-md border border-line px-2 text-right font-semibold"
                                        value={quantity(line)}
                                        onChange={(e) => setQty((q) => ({ ...q, [line.id]: e.target.value.replace(/\D/g, '').slice(0, 6) }))}
                                    />
                                    <span className="text-ink-soft">{unit(line.pricing_unit, Number(quantity(line)) || 2)}</span>
                                </label>
                            </li>
                        ))}
                    </ul>
                </Card>
            ))}
        </div>
    );
}
