// Renders the report pages (and the home page with the report tiles) with the REAL props captured from the controllers
// (tests/Feature/Tools/DumpReportsPropsTest.php). Skipped unless INERTIA_FIXTURES points at the dumped folder.
// Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import ReportsIndex from '@/Pages/App/Reports/Index.vue';
import ReportsSales from '@/Pages/App/Reports/Sales.vue';
import ReportsStock from '@/Pages/App/Reports/Stock.vue';
import ReportsDues from '@/Pages/App/Reports/Dues.vue';
import ReportsMortgage from '@/Pages/App/Reports/Mortgage.vue';
import ReportsOldGold from '@/Pages/App/Reports/OldGold.vue';
import ReportsDaily from '@/Pages/App/Reports/Daily.vue';
import Home from '@/Pages/App/Home.vue';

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

describe.skipIf(!dir || !existsSync(join(dir || '.', 'App_Reports_Index.json')))('report pages render with the real controller props', () => {
    const cases = [
        ['App_Reports_Index', ReportsIndex, ['বিক্রি রিপোর্ট', 'মজুদ রিপোর্ট', 'গ্রাহকের বাকি', 'বন্ধক রিপোর্ট', 'পুরাতন স্বর্ণ রিপোর্ট', 'দৈনিক সারাংশ']],
        ['App_Reports_Sales', ReportsSales, ['৳১,৯০,৮৫০.০০', '৳৯,০৮৮.৩০', '৳৫০০.৪০', '৳৪০,৮৪৯.৫০', 'রহিমা বেগম', 'ভুল ওজন', '22K', 'CSV ডাউনলোড', 'মিরপুর শাখা']],
        ['App_Reports_Stock', ReportsStock, ['খাতার সাথে মিল', 'মিলেছে', '০–৩০ দিন', 'সময়কালে বিক্রি']],
        ['App_Reports_Dues', ReportsDues, ['রহিমা বেগম', '৳৪০,৮৪৯.৫০', 'আদায় সবসময় সবচেয়ে পুরনো বাকি থেকে কাটা হয়।']],
        ['App_Reports_Mortgage', ReportsMortgage, ['মেয়াদ পেরিয়েছে', '৳৫০,০০০.০০', 'রহিমা বেগম']],
        ['App_Reports_OldGold', ReportsOldGold, ['৳১,০৬,৪০০.০০', 'ক্রয়', 'বাতিল লেনদেন (হিসাবে ধরা হয়নি)', '21K']],
        ['App_Reports_Daily', ReportsDaily, ['দিনশেষের নগদ', 'ভাড়া', '৳২,০০০.০০', 'বিকাশ', 'নগদ ও ব্যাংক']],
        ['App_Home_Reports', Home, ['মজুদ স্বর্ণ (বিশুদ্ধ, গ্রাম)', 'এই মাসের বিক্রি', 'বন্ধকে বাকি আসল', 'মেয়াদ পেরোনো বন্ধক']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const page = load(name);
            const html = await render(component, declared(component, page), page.props);
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('English renders the sales and stock reports', async () => {
        const sales = load('App_Reports_Sales');
        const html = await render(ReportsSales, declared(ReportsSales, sales), sales.props, 'en');
        expect(html).toContain('VAT collected');
        expect(html).toContain('৳1,90,850.00');
        const stock = load('App_Reports_Stock');
        const s = await render(ReportsStock, declared(ReportsStock, stock), stock.props, 'en');
        expect(s).toContain('Matches'); // stock journals: the dumped business reconciles (docs/jewellery/10_STOCK_LEDGER.md)
    });
});
