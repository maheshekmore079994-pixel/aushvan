import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import type { Bill, Customer } from '@/features/sales/api';
import { billShareText, reminderText, whatsAppUrl } from './WhatsApp';

const bill: Bill = {
    id: 55, invoice_no: '26-27/000123', doc_kind: 'tax_invoice', status: 'completed', cancelled: null, can_cancel: false, can_return: false, returns: [],
    sale_date: '2026-11-11', completed_at: '2026-11-11T05:00:00+00:00', cashier: 'Ravi', pharmacist: null,
    customer: { id: 7, name: 'Ramesh Patil', mobile: '9800000010', village: 'Wadgaon', balance_paise: 125000 }, prescription: null,
    shop: { name: 'Shree Medical', address: null, village: 'Wadgaon', taluka: null, district: null, pincode: null, phone: '9800000000', gst_mode: 'regular', gstin: null, drug_licences: [], footer: null },
    has_medicines: true,
    items: [
        { line_no: 1, product_name: 'Crocin 500 Tablet', hsn_code: null, schedule_code: null, batch_no: null, expiry_date: null, unit_code: 'STRIP', qty: 2, mrp_paise: 3000, pack_price_paise: 3000, pack_factor: 15, unit_factor: 15, gross_paise: 6000, discount_paise: 0, tax_rate_percent: '5.00', line_total_paise: 6000, returned_qty: 0 },
        { line_no: 2, product_name: 'Parle-G', hsn_code: null, schedule_code: null, batch_no: null, expiry_date: null, unit_code: 'PCS', qty: 1, mrp_paise: 1000, pack_price_paise: 1000, pack_factor: 1, unit_factor: 1, gross_paise: 1000, discount_paise: 0, tax_rate_percent: '18.00', line_total_paise: 1000, returned_qty: 0 },
    ],
    totals: { gross_paise: 7000, discount_paise: 0, taxable_paise: 6500, cgst_paise: 250, sgst_paise: 250, igst_paise: 0, cess_paise: 0, round_off_paise: 0, total_paise: 7000, paid_paise: 2000, credit_paise: 5000 },
    tax_summary: [], payments: [{ method: 'cash', amount_paise: 2000, reference_no: null }], refunds: [],
};
const unit = (code: string, count = 2) => (code === 'STRIP' ? (count === 1 ? 'strip' : 'strips') : 'pcs');

describe('WhatsApp sharing', () => {
    it('builds a wa.me link with the Indian country code, or without a number', () => {
        expect(whatsAppUrl('9800000010', 'hi there')).toBe('https://wa.me/919800000010?text=hi%20there');
        expect(whatsAppUrl('+91 98000-00010', 'x')).toBe('https://wa.me/919800000010?text=x');
        expect(whatsAppUrl(null, 'x')).toBe('https://wa.me/?text=x');
        expect(whatsAppUrl('12345', 'x')).toBe('https://wa.me/?text=x');
    });

    it('writes the bill with lines, total, udhar and the shop phone', async () => {
        await i18n.changeLanguage('en');
        const text = billShareText(bill, i18n.t, 'en', unit);
        expect(text.split('\n')).toEqual([
            '*Shree Medical*',
            'Bill 26-27/000123 of 11 Nov 2026',
            '',
            'Crocin 500 Tablet × 2 strips = ₹60.00',
            'Parle-G × 1 pcs = ₹10.00',
            '',
            'Total: ₹70.00',
            'Paid: ₹20.00',
            'Added to udhar: ₹50.00',
            'Udhar balance now: ₹1,250.00',
            '',
            'Thank you for shopping with us.',
            'Shree Medical · 9800000000',
        ]);
    });

    it('leaves out the udhar lines on a fully paid bill and writes Marathi when the screen is Marathi', async () => {
        await i18n.changeLanguage('mr');
        const paid = { ...bill, customer: null, totals: { ...bill.totals, paid_paise: 7000, credit_paise: 0 } };
        const text = billShareText(paid, i18n.t, 'mr', unit);
        expect(text).not.toContain('₹20.00');
        expect(text).toContain('एकूण: ₹70.00');
        expect(text).toContain('धन्यवाद');
        await i18n.changeLanguage('en');
    });

    it('writes a polite reminder with the balance', () => {
        const customer: Customer = { id: 7, name: 'Ramesh Patil', mobile: '9800000010', village: null, address: null, notes: null, credit_limit_paise: 0, balance_paise: 125000, last_payment_at: null, days_since_payment: 45, overdue: true };
        expect(reminderText(customer, 'Shree Medical', i18n.t)).toBe('Namaste Ramesh Patil, a gentle reminder from Shree Medical: your udhar balance is ₹1,250.00. Please pay when convenient. Thank you.');
    });
});
