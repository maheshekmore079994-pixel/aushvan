import clsx from 'clsx';
import { MessageCircle } from 'lucide-react';
import type { TFunction } from 'i18next';
import type { Bill, Customer } from '@/features/sales/api';
import { formatMoney } from '@/lib/money';

/**
 * WhatsApp sharing without any paid API (D-075): a wa.me link opens WhatsApp (phone or desktop) with the
 * text filled in; the operator reads it and presses Send. A 10-digit Indian number gets the 91 prefix;
 * without a number WhatsApp asks whom to send it to.
 */
export function whatsAppUrl(mobile: string | null | undefined, text: string): string {
    const digits = (mobile ?? '').replace(/\D/g, '');
    const phone = digits.length === 10 ? `91${digits}` : digits.length > 10 ? digits : '';
    return `https://wa.me/${phone}?text=${encodeURIComponent(text)}`;
}

/** A link styled like a secondary button that opens WhatsApp in a new window. */
export function WhatsAppLink({ mobile, text, children, className }: { mobile: string | null | undefined; text: string; children: React.ReactNode; className?: string }) {
    return (
        <a
            href={whatsAppUrl(mobile, text)}
            target="_blank"
            rel="noopener noreferrer"
            className={clsx(
                'inline-flex min-h-9.5 items-center justify-center gap-2 rounded-md border border-line bg-white px-3.5 text-sm font-semibold text-ink shadow-xs transition-colors hover:border-success/50 hover:bg-success-soft print:hidden',
                className,
            )}
        >
            <MessageCircle className="size-5 text-success" aria-hidden />
            {children}
        </a>
    );
}

const date = (iso: string, language: string) => new Date(`${iso}T00:00:00`).toLocaleDateString(`${language}-IN-u-nu-latn`, { dateStyle: 'medium' });

/** The bill as a short WhatsApp message in the screen's language. */
export function billShareText(bill: Bill, t: TFunction, language: string, unit: (code: string, count?: number) => string): string {
    const lines = [
        `*${bill.shop.name}*`,
        t('share.bill_intro', { no: bill.invoice_no, date: date(bill.sale_date, language) }),
        '',
        ...bill.items.map((item) => `${item.product_name} × ${item.qty} ${unit(item.unit_code, item.qty)} = ${formatMoney(item.line_total_paise)}`),
        '',
        `${t('share.total')}: ${formatMoney(bill.totals.total_paise)}`,
    ];
    if (bill.totals.credit_paise > 0) {
        lines.push(`${t('share.paid')}: ${formatMoney(bill.totals.paid_paise)}`, `${t('share.udhar_added')}: ${formatMoney(bill.totals.credit_paise)}`);
        if (bill.customer) lines.push(`${t('share.balance')}: ${formatMoney(bill.customer.balance_paise)}`);
    }
    lines.push('', t('share.thanks'));
    if (bill.shop.phone) lines.push(`${bill.shop.name} · ${bill.shop.phone}`);
    return lines.join('\n');
}

/** A polite reminder of what a customer owes. */
export function reminderText(customer: Customer, shopName: string, t: TFunction): string {
    return t('share.reminder', { name: customer.name, shop: shopName, amount: formatMoney(customer.balance_paise) });
}
