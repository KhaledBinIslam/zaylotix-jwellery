// Renders the ornament pages, the POS with its ornament section, invoices with ornament lines (screen and A4/80/58 prints),
// the Sales/Stock reports and Home with the REAL props captured from the controllers (tests/Feature/Tools/DumpOrnamentsPropsTest.php).
// Skipped unless INERTIA_FIXTURES points at the dumped folder. Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import OrnamentsIndex from '@/Pages/App/Ornaments/Index.vue';
import OrnamentsShow from '@/Pages/App/Ornaments/Show.vue';
import OrnamentsLabels from '@/Pages/App/Ornaments/Labels.vue';
import PosIndex from '@/Pages/App/Pos/Index.vue';
import InvoicesShow from '@/Pages/App/Invoices/Show.vue';
import InvoicesPrint from '@/Pages/App/Invoices/Print.vue';
import ReportsSales from '@/Pages/App/Reports/Sales.vue';
import ReportsStock from '@/Pages/App/Reports/Stock.vue';
import Home from '@/Pages/App/Home.vue';

vi.mock('@inertiajs/vue3', () => import('./support/inertiaMock.js'));

const dir = process.env.INERTIA_FIXTURES;
const load = (name) => JSON.parse(readFileSync(join(dir, `${name}.json`), 'utf8'));

async function render(component, props, shared = {}, lang = 'bn') {
    setPageProps({ permissions: [], features: ['ornaments'], flash: {}, ...shared, auth: { user: { id: 1, role: 'owner', name: 'Owner', lang } }, shop: { name: 'রহমান জুয়েলার্স', lang } });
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

describe.skipIf(!dir || !existsSync(dir))('ornament pages render with the real controller props', () => {
    const cases = [
        // 4 চোকার + 5 ঝুমকা here; at cost 2,400.00 + 600.50; at sale 4 × 1,500.00 + 5 × 350.50
        ['App_Ornaments_Index', OrnamentsIndex, ['অর্নামেন্টস স্টক', 'চোকার', 'ঝুমকা', 'CHK-1', '৳৩,০০০.৫০', '৳৭,৭৫২.৫০', '৯', 'কম মজুদ', '৪ পিস']],
        ['App_Ornaments_Show', OrnamentsShow, ['চোকার', 'CHK-1', 'মজুদের ইতিহাস', 'শাখায় পাঠানো', 'বিক্রি', 'মিরপুর শাখা', '৳১,৫০০.০০']],
        ['App_Ornaments_Labels', OrnamentsLabels, ['অর্নামেন্ট লেবেল', 'চোকার', 'JHM-1', '৳৩৫০.৫০', 'পরীক্ষা করা হয়নি']],
        ['App_Pos_Index_Ornaments', PosIndex, ['অর্নামেন্টস (পিস হিসেবে)', 'অর্নামেন্টের নাম, কোড বা বারকোড']],
        // 3 × 1,500.00 − 100.00 + 2 × 350.50 = 5,101.00 + VAT 255.05 = 5,356.05 → 5,360.00
        ['App_Invoices_Show_Ornaments', InvoicesShow, ['অর্নামেন্টস', 'CHK-1', 'JHM-1', '৳৪,৫০০.০০', '৳৭০১.০০', '৳৫,৩৬০.০০']],
        ['App_Invoices_Show_Mixed', InvoicesShow, ['সোনার আংটি', 'অর্নামেন্টস', '৳১,২৭,০৫০.০০', 'রহিমা বেগম']],
        ['App_Invoices_Print_A4_Mixed', InvoicesPrint, ['সোনার আংটি', 'অর্নামেন্টস', 'CHK-1', '৳১,২৭,০৫০.০০']],
        ['App_Invoices_Print_80_Ornaments', InvoicesPrint, ['অর্নামেন্টস', 'চোকার', '৩ × ৳১,৫০০.০০', '৳৫,৩৬০.০০']],
        ['App_Invoices_Print_58_Mixed', InvoicesPrint, ['সোনার আংটি', 'চোকার', '৳১,২৭,০৫০.০০']],
        ['App_Reports_Sales_Ornaments', ReportsSales, ['অর্নামেন্টস বিক্রি', 'চোকার', 'কানের দুল']],
        ['App_Reports_Stock_Ornaments', ReportsStock, ['অর্নামেন্টস মজুদ', '৳১০,৭৫২.৫০', '1235']],
        ['App_Home_Ornaments', Home, ['অর্নামেন্টস মজুদ (পিস)']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const page = load(name);
            const html = await render(component, declared(component, page), page.props);
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('English renders the ornament list and an ornament invoice', async () => {
        const list = load('App_Ornaments_Index');
        expect(await render(OrnamentsIndex, declared(OrnamentsIndex, list), list.props, 'en')).toContain('Stock value (at sale price)');
        const inv = load('App_Invoices_Show_Ornaments');
        expect(await render(InvoicesShow, declared(InvoicesShow, inv), inv.props, 'en')).toContain('Ornaments');
    });

    it('a user without cost permission sees no cost figures', async () => {
        const page = load('App_Ornaments_Index');
        const props = declared(OrnamentsIndex, page);
        const html = await render(OrnamentsIndex, {
            ...props,
            totals: { ...props.totals, value_cost: null },
            products: { ...props.products, data: props.products.data.map((p) => ({ ...p, cost_price: null })) },
            can: { ...props.can, manage: false, seeCost: false },
        }, page.props);
        expect(html).not.toContain('মজুদের মূল্য (ক্রয় দরে)');
        expect(html).not.toContain('নতুন অর্নামেন্ট');
    });

    it('the POS without the feature shows no ornament section', async () => {
        const page = load('App_Pos_Index_Ornaments');
        const html = await render(PosIndex, { ...declared(PosIndex, page), ornaments: false }, page.props);
        expect(html).not.toContain('অর্নামেন্টস (পিস হিসেবে)');
    });
});
