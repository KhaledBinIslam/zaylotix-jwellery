// Renders the POS and invoice pages with the REAL props captured from the controllers (tests/Feature/Tools/DumpSalesPropsTest.php).
// Skipped unless INERTIA_FIXTURES points at the dumped folder. Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import PosIndex from '@/Pages/App/Pos/Index.vue';
import InvoicesIndex from '@/Pages/App/Invoices/Index.vue';
import InvoicesShow from '@/Pages/App/Invoices/Show.vue';
import InvoicesPrint from '@/Pages/App/Invoices/Print.vue';

vi.mock('@inertiajs/vue3', () => import('./support/inertiaMock.js'));

const dir = process.env.INERTIA_FIXTURES;
const load = (name) => JSON.parse(readFileSync(join(dir, `${name}.json`), 'utf8'));

async function render(component, props, shared = {}, lang = 'bn') {
    setPageProps({ permissions: [], features: [], flash: {}, ...shared, auth: { user: { id: 1, role: 'owner', name: 'Owner', lang } }, shop: { name: 'রহমান জুয়েলার্স', lang } });
    const warnings = [];
    const app = createSSRApp(component, props);
    app.config.warnHandler = (msg) => warnings.push(msg);
    app.config.globalProperties.route = globalThis.route;
    const html = await renderToString(app);
    expect(warnings).toEqual([]);
    expect(html).not.toMatch(/undefined|NaN|\[object Object\]/);
    expect(html.length).toBeGreaterThan(200);

    return html;
}
const declared = (component, page) => Object.fromEntries(Object.entries(page.props).filter(([k]) => Object.keys(component.props || {}).includes(k)));

describe.skipIf(!dir || !existsSync(dir))('POS and invoice pages render with the real controller props', () => {
    const cases = [
        ['App_Pos_Index', PosIndex, ['বিক্রি (POS)', 'আজকের রেট', '৳১,১৮,০০০.০০', 'কার্ট খালি', 'নগদ']],
        ['App_Invoices_Index', InvoicesIndex, ['চালান', '৳১,৯০,৮৫০.০০', '৳৪০,৮৪৯.৫০', 'রহিমা বেগম', 'বাতিল']],
        ['App_Invoices_Show', InvoicesShow, ['সোনার আংটি', '১১.৬৬৪ গ্রাম', '৳১,২৪,৯৫০.০০', '৳৫০,০০০.৫০', 'TX9', 'চালান বাতিল', '−৳৪.৩০']],
        ['App_Invoices_Show_Cancelled', InvoicesShow, ['বাতিল', 'ভুল গহনা', 'বাতিলের উল্টো এন্ট্রি']],
        ['App_Invoices_Print_A4', InvoicesPrint, ['রহমান জুয়েলার্স', 'তাঁতীবাজার, ঢাকা', '123456789012', '000123456-0101', 'TRAD/DSCC/1234', 'বিক্রয় চালান', '১ ভরি', 'স্বাক্ষর']],
        ['App_Invoices_Print_80', InvoicesPrint, ['সোনার আংটি', 'প্রতি ভরি ৳১,১৮,০০০.০০', '৳১,৯০,৮৫০.০০']],
        ['App_Invoices_Print_58', InvoicesPrint, ['চেইন', '৳৪০,৮৪৯.৫০']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const page = load(name);
            const html = await render(component, declared(component, page), page.props);
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('the print follows the SHOP language, not the viewer\'s', async () => {
        const page = load('App_Invoices_Print_A4');
        const html = await render(InvoicesPrint, { ...declared(InvoicesPrint, page), printLang: 'en' }, page.props, 'bn');
        expect(html).toContain('Sales invoice');
        expect(html).toContain('Rahman Jewellers');
        expect(html).toContain('11.664 g');
    });

    it('English renders the invoice page', async () => {
        const page = load('App_Invoices_Show');
        const html = await render(InvoicesShow, declared(InvoicesShow, page), page.props, 'en');
        expect(html).toContain('Grand total');
        expect(html).toContain('৳1,90,850.00');
    });

    it('a cashier without discount permission sees no discount or rate fields', async () => {
        const page = load('App_Pos_Index');
        const html = await render(PosIndex, { ...declared(PosIndex, page), can: { discount: false, credit: false, viewInvoices: true } }, page.props);
        expect(html).not.toContain('রেট বদলান');
    });
});
