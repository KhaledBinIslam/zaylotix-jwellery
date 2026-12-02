// Renders the customer-ledger, accounts and khata pages with the REAL props captured from the controllers
// (tests/Feature/Tools/DumpLedgerScreensPropsTest.php). Skipped unless INERTIA_FIXTURES points at the dumped folder.
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import LedgerIndex from '@/Pages/App/Ledger/Index.vue';
import LedgerShow from '@/Pages/App/Ledger/Show.vue';
import AccountsIndex from '@/Pages/App/Accounts/Index.vue';
import AccountsShow from '@/Pages/App/Accounts/Show.vue';
import KhataIndex from '@/Pages/App/Khata/Index.vue';

vi.mock('@inertiajs/vue3', () => import('./support/inertiaMock.js'));

const dir = process.env.INERTIA_FIXTURES;

async function render(component, page, lang = 'bn') {
    setPageProps({ permissions: [], features: [], flash: {}, ...page.props, auth: { user: { id: 1, role: 'owner', name: 'Owner', lang } }, shop: { name: 'রহমান জুয়েলার্স', lang } });
    const declared = Object.keys(component.props || {});
    const props = Object.fromEntries(Object.entries(page.props).filter(([k]) => declared.includes(k)));
    const warnings = [];
    const app = createSSRApp(component, props);
    app.config.warnHandler = (msg) => warnings.push(msg);
    app.config.globalProperties.route = globalThis.route;
    const html = await renderToString(app);
    expect(warnings).toEqual([]);
    expect(html).not.toMatch(/undefined|NaN|\[object Object\]/);

    return html;
}

describe.skipIf(!dir || !existsSync(dir))('ledger, accounts and khata pages render with the real controller props', () => {
    const cases = [
        // dues: 125000.50 opening − 25000 collected = 100000.50 ; 11.664 g of 22K deposited = 10.692 g fine
        ['App_Ledger_Index', LedgerIndex, ['রহিমা বেগম', '৳১,০০,০০০.৫০', '১০.৬৯২']],
        ['App_Ledger_Show', LedgerShow, ['রহিমা বেগম', '৳১,০০,০০০.৫০', 'আদায় / জমা', 'প্রারম্ভিক জের']],
        ['App_Accounts_Index', AccountsIndex, ['হিসাব বই', 'ট্রায়াল ব্যালেন্স', 'মিলেছে']],
        ['App_Accounts_Show', AccountsShow, ['জার্নাল', 'ডেবিট']],
        ['App_Khata_Index', KhataIndex, ['দৈনিক খাতা', '৳১,৫০০.২৫', '৳২৫,০০০.০০']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const html = await render(component, JSON.parse(readFileSync(join(dir, `${name}.json`), 'utf8')));
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('also renders in English', async () => {
        const html = await render(LedgerIndex, JSON.parse(readFileSync(join(dir, 'App_Ledger_Index.json'), 'utf8')), 'en');
        expect(html).toContain('Customer ledger');
        expect(html).toContain('৳1,00,000.50');
    });
});
