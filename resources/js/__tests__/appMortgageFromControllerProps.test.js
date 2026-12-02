// Renders the mortgage pages with the REAL props captured from the controllers (tests/Feature/Tools/DumpMortgagePropsTest.php).
// Skipped unless INERTIA_FIXTURES points at the dumped folder. Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import MortgagesIndex from '@/Pages/App/Mortgages/Index.vue';
import MortgagesCreate from '@/Pages/App/Mortgages/Create.vue';
import MortgagesShow from '@/Pages/App/Mortgages/Show.vue';
import MortgagesPrint from '@/Pages/App/Mortgages/Print.vue';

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

describe.skipIf(!dir || !existsSync(dir))('mortgage pages render with the real controller props', () => {
    const cases = [
        // active loan as of 2026-06-01: 48,000 principal; 48,000 x 2 x 121 / 3000 = 3,872.00 interest
        ['App_Mortgages_Index', MortgagesIndex, ['বন্ধক', 'রহিমা বেগম', '৳৪৮,০০০.০০', '৳৩,৮৭২.০০', 'ছাড়ানো হয়েছে']],
        ['App_Mortgages_Create', MortgagesCreate, ['নতুন বন্ধক', 'সুদের পদ্ধতি', 'বেছে নিন', 'মোট ওজন']],
        ['App_Mortgages_Show', MortgagesShow, ['সোনার বালা', '৳৩,৮৭২.০০', 'সম্ভাব্য সুদের তালিকা', 'মেয়াদ বৃদ্ধি', 'ছাড়ানো']],
        ['App_Mortgages_Show_Redeemed', MortgagesShow, ['ছাড়ানো হয়েছে', '৳৫১,০০০.০০']],
        ['App_Mortgages_Statement', MortgagesShow, ['৳৪৮,৯৬০.০০', '৳৯৬০.০০']],
        ['App_Mortgages_Print_Agreement', MortgagesPrint, ['রহমান জুয়েলার্স', 'বন্ধক চুক্তিপত্র', 'দোকানের নিজের লেখা শর্ত', 'গ্রাহকের স্বাক্ষর']],
        ['App_Mortgages_Print_Receipt', MortgagesPrint, ['বন্ধক রসিদ', 'সোনার বালা']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const page = load(name);
            const html = await render(component, declared(component, page), page.props);
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('English renders the mortgage page', async () => {
        const page = load('App_Mortgages_Show');
        const html = await render(MortgagesShow, declared(MortgagesShow, page), page.props, 'en');
        expect(html).toContain('Payable to redeem');
        expect(html).toContain('Simple on outstanding');
    });

    it('a viewer without manage/redeem permission sees no action buttons', async () => {
        const page = load('App_Mortgages_Show');
        const html = await render(MortgagesShow, { ...declared(MortgagesShow, page), can: { manage: false, redeem: false, cancel: false, otherBranch: false } }, page.props);
        expect(html).not.toContain('সুদ / আসল জমা');
    });
});
