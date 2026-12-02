// Renders the subscription renewal page with the REAL props captured from the controller
// (tests/Feature/Tools/DumpBillingPropsTest.php). Skipped unless INERTIA_FIXTURES points at the dumped folder.
// Fails on any Vue warning or undefined/NaN/[object Object], and on any gateway credential reaching the props.
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import SubscriptionRenewal from '@/Pages/App/Settings/SubscriptionRenewal.vue';

vi.mock('@inertiajs/vue3', () => import('./support/inertiaMock.js'));

const dir = process.env.INERTIA_FIXTURES;
const load = (name) => JSON.parse(readFileSync(join(dir, `${name}.json`), 'utf8'));

async function render(props, shared = {}, lang = 'bn') {
    setPageProps({ permissions: [], features: [], flash: {}, ...shared, auth: { user: { id: 1, role: 'owner', name: 'Owner', lang } }, shop: { name: 'Shop', lang } });
    const warnings = [];
    const app = createSSRApp(SubscriptionRenewal, props);
    app.config.warnHandler = (msg) => warnings.push(msg);
    app.config.globalProperties.route = globalThis.route;
    const html = await renderToString(app);
    expect(warnings).toEqual([]);
    expect(html).not.toMatch(/undefined|NaN|\[object Object\]/);
    return html;
}
const declared = (page) => Object.fromEntries(Object.entries(page.props).filter(([k]) => Object.keys(SubscriptionRenewal.props || {}).includes(k)));

describe.skipIf(!dir || !existsSync(join(dir || '.', 'App_Settings_SubscriptionRenewal.json')))('subscription renewal page renders with the real controller props', () => {
    it('never carries a gateway credential', () => {
        for (const name of ['App_Settings_SubscriptionRenewal', 'App_Settings_SubscriptionRenewal_Returned']) {
            expect(JSON.stringify(load(name))).not.toContain('DUMP-SECRET');
        }
    });

    it('shows plan, fee, days left, only the enabled providers, history and the untested warning (Bangla)', async () => {
        const page = load('App_Settings_SubscriptionRenewal');
        expect(page.props.providers).toEqual(['bkash', 'sslcommerz']);
        const html = await render(declared(page), page.props);
        for (const text of ['সাবস্ক্রিপশন নবায়ন', 'standard', '৫ দিন বাকি', 'bKash দিয়ে পরিশোধ', 'SSLCommerz (কার্ড) দিয়ে পরিশোধ', 'ZLXSUB-20261101-AAAA', 'সম্পন্ন', 'ব্যর্থ', 'পরীক্ষা করা হয়নি']) {
            expect(html, text).toContain(text);
        }
        expect(html).not.toContain('Nagad দিয়ে পরিশোধ');
    });

    it('renders in English', async () => {
        const page = load('App_Settings_SubscriptionRenewal');
        const html = await render(declared(page), page.props, 'en');
        for (const text of ['Subscription renewal', '5 days left', 'Pay with bKash', 'Online payment history', 'has not yet been tested']) expect(html, text).toContain(text);
    });

    it('after returning from the gateway it shows the waiting state for this shop\'s reference', async () => {
        const page = load('App_Settings_SubscriptionRenewal_Returned');
        expect(page.props.returned).toMatchObject({ reference: 'ZLXSUB-20261202-CCCC', status: 'pending' });
        const html = await render(declared(page), page.props);
        expect(html).toContain('নিশ্চিতকরণের অপেক্ষায়');
    });
});