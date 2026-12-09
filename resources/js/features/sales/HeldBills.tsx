import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { Alert, Button, Modal, TextField } from '@/components/ui';
import { useToast } from '@/components/toast';
import { ApiError, NetworkError } from '@/lib/api';
import { deleteHeldBill, fetchHeldBill, holdBill, useHeldBills, type CartCustomer, type CartLine, type HeldBillDetail } from './api';

/** Asks for a name or note and puts the cart on hold on the server (B10). */
export function HoldDialog({ open, lines, customer, onClose, onHeld }: { open: boolean; lines: CartLine[]; customer: CartCustomer | null; onClose: () => void; onHeld: () => void }) {
    const { t } = useTranslation();
    const toast = useToast();
    const [label, setLabel] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const suggested = customer?.name ?? '';

    async function submit(event: FormEvent) {
        event.preventDefault();
        const text = (label.trim() || suggested).trim();
        if (text === '') {
            setError(t('pos.hold_label_required'));
            return;
        }
        setBusy(true);
        setError(null);
        try {
            const held = await holdBill(text.slice(0, 60), lines, customer?.id ?? null);
            toast('success', t('pos.held', { label: held.label }));
            setLabel('');
            onHeld();
        } catch (e) {
            if (e instanceof NetworkError) setError(t('app.no_connection_help'));
            else if (e instanceof ApiError) setError(e.code ? t(`errors.${e.code}`, { defaultValue: e.message }) : e.message);
            else setError(t('app.error_generic'));
        } finally {
            setBusy(false);
        }
    }

    return (
        <Modal title={t('pos.hold_title')} open={open} onClose={onClose} closeLabel={t('common.close')}>
            <form onSubmit={submit} className="dialog-body flex flex-col gap-3" noValidate>
                {error && <Alert>{error}</Alert>}
                <TextField label={t('pos.hold_label')} value={label} onChange={setLabel} placeholder={suggested || undefined} help={t('pos.hold_help')} maxLength={60} />
                <div className="flex justify-end gap-2">
                    <Button variant="secondary" type="button" onClick={onClose}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" busy={busy}>
                        {t('pos.hold')}
                    </Button>
                </div>
            </form>
        </Modal>
    );
}

/** The shop's bills on hold; Resume gives the cart back to the sale screen, which prices it afresh. */
export function HeldBillsDialog({ open, cartBusy, onClose, onResume }: { open: boolean; cartBusy: boolean; onClose: () => void; onResume: (held: HeldBillDetail) => void }) {
    const { t, i18n } = useTranslation();
    const toast = useToast();
    const held = useHeldBills();
    const [working, setWorking] = useState<number | null>(null);

    async function resume(id: number) {
        setWorking(id);
        try {
            const detail = await fetchHeldBill(id);
            await deleteHeldBill(id);
            onResume(detail);
            if (detail.dropped.length > 0) toast('error', t('pos.resumed_dropped', { names: detail.dropped.join(', ') }));
        } catch (e) {
            toast('error', e instanceof ApiError && e.status === 404 ? t('pos.held_gone') : t('app.no_connection'));
        } finally {
            setWorking(null);
            void held.refetch();
        }
    }

    async function remove(id: number) {
        setWorking(id);
        try {
            await deleteHeldBill(id);
        } catch {
            toast('error', t('app.no_connection'));
        } finally {
            setWorking(null);
            void held.refetch();
        }
    }

    const time = (iso: string) => new Date(iso).toLocaleTimeString(i18n.language, { hour: '2-digit', minute: '2-digit' });

    return (
        <Modal title={t('pos.held_bills')} open={open} onClose={onClose} closeLabel={t('common.close')}>
            <div className="dialog-body flex flex-col gap-3">
                {cartBusy && <Alert tone="warning">{t('pos.resume_blocked')}</Alert>}
                {held.isError && <Alert>{t('app.no_connection_help')}</Alert>}
                {held.data && held.data.length === 0 && <p className="text-ink-soft">{t('pos.held_none')}</p>}
                {held.data && held.data.length > 0 && (
                    <ul className="flex flex-col divide-y divide-line">
                        {held.data.map((row) => (
                            <li key={row.id} className="flex flex-wrap items-center gap-3 py-2">
                                <span className="min-w-0 flex-1">
                                    <span className="block truncate font-semibold">{row.label}</span>
                                    <span className="block text-sm text-ink-soft">
                                        {t('pos.held_by', { name: row.held_by, items: row.items })} · {time(row.held_at)}
                                    </span>
                                </span>
                                <Button variant="ghost" disabled={working !== null} onClick={() => remove(row.id)} aria-label={`${t('pos.delete_held')} ${row.label}`}>
                                    {t('pos.delete_held')}
                                </Button>
                                <Button disabled={cartBusy || working !== null} busy={working === row.id} onClick={() => resume(row.id)} aria-label={`${t('pos.resume')} ${row.label}`}>
                                    {t('pos.resume')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </Modal>
    );
}
