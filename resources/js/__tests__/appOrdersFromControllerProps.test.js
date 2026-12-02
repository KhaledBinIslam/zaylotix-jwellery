// Renders the custom order pages with the REAL props captured from the controllers (tests/Feature/Tools/DumpOrdersPropsTest.php).
// Skipped unless INERTIA_FIXTURES points at the dumped folder. Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import OrdersIndex from '@/Pages/App/Orders/Index.vue';
import OrdersCreate from '@/Pages/App/Orders/Create.vue';
import OrdersShow from '@/Pages/App/Orders/Show.vue';
import OrdersPrint from '@/Pages/App/Orders/Print.vue';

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

describe.skipIf(!dir || !existsSync(dir))('custom order pages render with the real controller props', () => {
    const cases = [
        // open order: 50,000 cash + 20,000 bKash = 70,000 held
        ['App_Orders_Index', OrdersIndex, ['কাস্টম অর্ডার', 'রহিমা বেগম', 'সোনার বালা ২ পিস', '৳৭০,০০০.০০', 'ডেলিভারি হয়েছে', 'বাতিল']],
        ['App_Orders_Create', OrdersCreate, ['নতুন কাস্টম অর্ডার', 'আনুমানিক ওজন (কমপক্ষে)', 'ক্যারেট', 'ডেলিভারির তারিখ']],
        ['App_Orders_Show', OrdersShow, ['সোনার বালা ২ পিস', 'ফুলের নকশা', 'অর্ডারে জমা থাকা অগ্রিম', '৳৭০,০০০.০০', 'অগ্রিম জমা নিন', 'প্রস্তুত হিসেবে চিহ্নিত করুন', 'অর্ডার বাতিল', 'বিকাশ']],
        ['App_Orders_Show_Delivered', OrdersShow, ['ডেলিভারি হয়েছে', 'বিক্রয়ে কাটা অগ্রিম', '৳৭০,০০০.০০', 'চালান']],
        ['App_Orders_Show_Cancelled', OrdersShow, ['বাতিল হয়েছে', 'গ্রাহক মত বদলেছেন', 'অগ্রিম ফেরত', '৳৫,০০০.০০', 'ব্যাংক']],
        ['App_Orders_Print', OrdersPrint, ['রহমান জুয়েলার্স', 'কাস্টম অর্ডার রসিদ', 'গ্রাহকের স্বাক্ষর', '৳৭০,০০০.০০']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const page = load(name);
            const html = await render(component, declared(component, page), page.props);
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('English renders the order page', async () => {
        const page = load('App_Orders_Show');
        const html = await render(OrdersShow, declared(OrdersShow, page), page.props, 'en');
        expect(html).toContain('Advance held for the order');
        expect(html).toContain('Estimate (gold value)');
    });

    it('a viewer without manage permission sees no action buttons', async () => {
        const page = load('App_Orders_Show');
        const html = await render(OrdersShow, { ...declared(OrdersShow, page), can: { advance: false, ready: false, deliver: false, cancel: false, otherBranch: false } }, page.props);
        expect(html).not.toContain('অগ্রিম জমা নিন');
        expect(html).not.toContain('প্রস্তুত হিসেবে চিহ্নিত করুন');
    });
});
