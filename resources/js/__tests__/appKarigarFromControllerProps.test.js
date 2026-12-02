// Renders the karigar / work order pages with the REAL props captured from the controllers (tests/Feature/Tools/DumpKarigarPropsTest.php).
// Skipped unless INERTIA_FIXTURES points at the dumped folder. Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import KarigarsIndex from '@/Pages/App/Karigars/Index.vue';
import KarigarsShow from '@/Pages/App/Karigars/Show.vue';
import WorkOrdersIndex from '@/Pages/App/WorkOrders/Index.vue';
import WorkOrdersCreate from '@/Pages/App/WorkOrders/Create.vue';
import WorkOrdersShow from '@/Pages/App/WorkOrders/Show.vue';
import WorkOrdersPrint from '@/Pages/App/WorkOrders/Print.vue';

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

describe.skipIf(!dir || !existsSync(dir))('karigar pages render with the real controller props', () => {
    const cases = [
        // karigar holds 0.5 g (open order) ; wages owed 4,950.00 (open) + 1,500.00 (fixed, completed) = 6,450.00
        ['App_Karigars_Index', KarigarsIndex, ['কারিগর', 'কালাম কারিগর', '৳৬,৪৫০.০০', '24K']],
        ['App_Karigars_Show', KarigarsShow, ['কারিগরের কাছে স্বর্ণ', '৳৬,৪৫০.০০', 'সোনার বালা ২ পিস', 'আংটি']],
        ['App_WorkOrders_Index', WorkOrdersIndex, ['ওয়ার্ক অর্ডার', 'কালাম কারিগর', '১০.০০০০% (অনুমোদিত ২%)', 'সম্পন্ন']],
        ['App_WorkOrders_Create', WorkOrdersCreate, ['নতুন ওয়ার্ক অর্ডার', 'মজুরির ধরন', 'অনুমোদিত ওয়েস্টেজ (%)', 'কালাম কারিগর']],
        ['App_WorkOrders_Show', WorkOrdersShow, ['সোনার বালা ২ পিস', 'এখন সম্পন্ন করলে ওয়েস্টেজ', '১.০০০০% (অনুমোদিত ২%)', '৳৪,৯৫০.০০', 'স্বর্ণ ইস্যু', 'স্বর্ণ/গহনা ফেরত']],
        ['App_WorkOrders_Show_Completed', WorkOrdersShow, ['চূড়ান্ত ওয়েস্টেজ', 'সীমার বেশি', '৳১,৫০০.০০']],
        ['App_WorkOrders_Show_KaratChange', WorkOrdersShow, ['চুড়ি ২২ক', '22K', '24K থেকে তৈরি']],
        ['App_WorkOrders_Print', WorkOrdersPrint, ['রহমান জুয়েলার্স', 'ওয়ার্ক অর্ডার / কারিগরের হিসাব', 'কারিগরের স্বাক্ষর', '৳৪,৯৫০.০০']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const page = load(name);
            const html = await render(component, declared(component, page), page.props);
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('English renders the work order page', async () => {
        const page = load('App_WorkOrders_Show');
        const html = await render(WorkOrdersShow, declared(WorkOrdersShow, page), page.props, 'en');
        expect(html).toContain('Wastage if completed now');
        expect(html).toContain('Per gram');
    });

    it('a viewer without gold/manage permission sees no action buttons', async () => {
        const page = load('App_WorkOrders_Show');
        const html = await render(WorkOrdersShow, { ...declared(WorkOrdersShow, page), can: { gold: false, manage: false, pay: false, cancel: false, acceptOverLimit: false, otherBranch: false } }, page.props);
        expect(html).not.toContain('স্বর্ণ/গহনা ফেরত</button>');
        expect(html).not.toContain('মজুরি পরিশোধ');
    });
});
