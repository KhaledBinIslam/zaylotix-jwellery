// Renders the old-gold pages (and the POS old-gold section) with the REAL props captured from the controllers
// (tests/Feature/Tools/DumpOldGoldPropsTest.php). Skipped unless INERTIA_FIXTURES points at the dumped folder.
// Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import OldGoldIndex from '@/Pages/App/OldGold/Index.vue';
import OldGoldCreate from '@/Pages/App/OldGold/Create.vue';
import OldGoldShow from '@/Pages/App/OldGold/Show.vue';
import OldGoldPrint from '@/Pages/App/OldGold/Print.vue';
import PosIndex from '@/Pages/App/Pos/Index.vue';
import InvoiceShow from '@/Pages/App/Invoices/Show.vue';
import InvoicePrint from '@/Pages/App/Invoices/Print.vue';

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

describe.skipIf(!dir || !existsSync(join(dir || '.', 'App_OldGold_Index.json')))('old-gold pages render with the real controller props', () => {
    const cases = [
        ['App_OldGold_Index', OldGoldIndex, ['পুরাতন স্বর্ণ', 'রহিমা বেগম', '৳১,৫৭,৬৪৪.৬১', 'বদল (চালানে)', 'বাতিল']],
        ['App_OldGold_Create', OldGoldCreate, ['পুরাতন স্বর্ণ ক্রয়', 'দোকানের খাদ বাদ: 5%', 'টুকরা যোগ করুন', 'নগদ']],
        ['App_OldGold_Show', OldGoldShow, ['পুরাতন চুড়ি', '21K', '৳১,০৬,৪০০.০০', '৳৫১,২৪৪.৬১', '৳১,৫৭,৬৪৪.৬১', 'BK7', 'ক্রয় বাতিল']],
        ['App_OldGold_Show_Cancelled', OldGoldShow, ['বাতিল', 'ভুল ওজন', 'বাতিলের উল্টো এন্ট্রি']],
        ['App_OldGold_Show_Exchange', OldGoldShow, ['বদল (চালানে)', 'চালানটি বাতিল করুন']],
        ['App_OldGold_Print_A4', OldGoldPrint, ['রহমান জুয়েলার্স', 'তাঁতীবাজার, ঢাকা', 'পুরাতন স্বর্ণ ক্রয় রসিদ', '৳১,৫৭,৬৪৪.৬১', 'গ্রাহকের স্বাক্ষর']],
        ['App_OldGold_Print_58', OldGoldPrint, ['21K', '৳১,০৬,৪০০.০০']],
        ['App_Pos_Index_OldGold', PosIndex, ['পুরাতন স্বর্ণ বদল', 'দোকানের খাদ বাদ: 5%']],
        ['App_Invoices_Show_Exchange', InvoiceShow, ['পুরাতন স্বর্ণ (বদল)', '21K', '৳১,০৬,৪০০.০০', 'টাকায় পরিশোধ', '৳১৩,১০০.০০', 'পুরাতন স্বর্ণে পরিশোধ', '৳১,১৯,৫০০.০০']],
        ['App_Invoices_Print_Exchange_A4', InvoicePrint, ['পুরাতন স্বর্ণ (বদল)', '21K', '৳১,০৬,৪০০.০০', 'পুরাতন স্বর্ণে পরিশোধ', '৳১৩,১০০.০০']],
        ['App_Invoices_Print_Exchange_80', InvoicePrint, ['পুরাতন স্বর্ণ (বদল)', '৳১,০৬,৪০০.০০', 'টাকায় পরিশোধ']],
        ['App_Invoices_Print_Exchange_58', InvoicePrint, ['পুরাতন স্বর্ণ (বদল)', '৳১,০৬,৪০০.০০', 'টাকায় পরিশোধ']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const page = load(name);
            const html = await render(component, declared(component, page), page.props);
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('English renders the transaction page', async () => {
        const page = load('App_OldGold_Show');
        const html = await render(OldGoldShow, declared(OldGoldShow, page), page.props, 'en');
        expect(html).toContain('Old-gold total value');
        expect(html).toContain('৳1,57,644.61');
    });

    it('the print follows the SHOP language', async () => {
        const page = load('App_OldGold_Print_A4');
        const html = await render(OldGoldPrint, { ...declared(OldGoldPrint, page), printLang: 'en' }, page.props, 'bn');
        expect(html).toContain('Old-gold purchase voucher');
        expect(html).toContain('Rahman Jewellers');
    });
});
