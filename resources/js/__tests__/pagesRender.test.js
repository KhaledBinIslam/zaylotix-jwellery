import { describe, expect, it, vi } from 'vitest';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import ShopsCreate from '@/Pages/Admin/Shops/Create.vue';
import ShopsEdit from '@/Pages/Admin/Shops/Edit.vue';
import ShopsIndex from '@/Pages/Admin/Shops/Index.vue';
import ShopsShow from '@/Pages/Admin/Shops/Show.vue';
import FeaturesIndex from '@/Pages/Admin/Features/Index.vue';
import SiteSettingsEdit from '@/Pages/Admin/SiteSettings/Edit.vue';
import SystemHealthIndex from '@/Pages/Admin/SystemHealth/Index.vue';
import AmbassadorsIndex from '@/Pages/Admin/Ambassadors/Index.vue';
import AmbassadorsShow from '@/Pages/Admin/Ambassadors/Show.vue';

vi.mock('@inertiajs/vue3', () => import('./support/inertiaMock.js'));

/**
 * Renders the REAL page components on the server with representative props and fails on any Vue warning (an
 * undefined template variable, a missing required prop, a wrong prop type) and on output that leaks
 * "undefined" / "NaN" / "[object Object]". The Vite build alone cannot catch these: it compiles a template that
 * reads a variable the script never defined without complaint, and the page then renders blank at runtime.
 */
async function render(component, props, shared = {}) {
    setPageProps({ auth: { admin: { id: 1, role: 'super_admin' } }, flash: {}, platformLogoUrl: null, ...shared });
    const warnings = [];
    const app = createSSRApp(component, props);
    app.config.warnHandler = (msg) => warnings.push(msg);
    // the real app installs ZiggyVue, which exposes route() to every template as a global property
    app.config.globalProperties.route = globalThis.route;
    const html = await renderToString(app);
    return { html, warnings };
}

function expectCleanRender({ html, warnings }) {
    expect(warnings).toEqual([]);
    expect(html).not.toMatch(/undefined|NaN|\[object Object\]/);
    expect(html.length).toBeGreaterThan(200);
}

const mortgage = { id: 1, key: 'mortgage', label_bn: 'বন্ধক', label_en: 'Gold mortgage', category: 'modules', monthly_price: '500.00', description: 'Loans against gold', is_active: true };

const mainShop = {
    id: 5, parent_shop_id: null, name: 'রহমান জুয়েলার্স', name_en: 'Rahman Jewellers', phone: '01711000001', area: 'Dhanmondi',
    address: null, owner_name: 'আব্দুর রহমান', lang: 'bn', plan: 'monthly', account_type: 'paid', status: 'active', monthly_fee: '1500.00',
    staff_limit: null, subscription_start: '2026-11-01', subscription_expiry: '2026-12-01', billing_follows_parent: false,
    brought_by_ambassador_id: null, created_at: '2026-11-01T00:00:00.000000Z',
};

const branchShop = { ...mainShop, id: 6, parent_shop_id: 5, name: 'রহমান – মিরপুর', phone: '01811000001', billing_follows_parent: true };

describe('admin: businesses', () => {
    it('Create renders with a generated password and the feature checklist', async () => {
        const out = await render(ShopsCreate, { features: [mortgage] });
        expectCleanRender(out);
        expect(out.html).toContain('Create business');
        expect(out.html).toContain('Gold mortgage');
        // the generated password is present in the input and satisfies the policy's character classes
        const pw = /id="owner_password"[^>]*value="([^"]+)"/.exec(out.html)?.[1];
        expect(pw, 'a first password is pre-filled').toBeTruthy();
        expect(pw).toMatch(/[a-z]/);
        expect(pw).toMatch(/[A-Z]/);
        expect(pw).toMatch(/\d/);
        expect(pw.length).toBeGreaterThanOrEqual(12);
    });

    it('Create renders when no optional features exist yet', async () => {
        const out = await render(ShopsCreate, { features: [] });
        expectCleanRender(out);
        expect(out.html).toContain('No optional features exist yet');
    });

    it('Edit renders a main business with branches, ambassador and owner reset (super admin)', async () => {
        const out = await render(ShopsEdit, {
            shop: mainShop, features: [mortgage], shopFeatureKeys: ['mortgage'], parentShopInfo: null,
            branches: [{ id: 6, name: 'রহমান – মিরপুর', area: 'Mirpur', status: 'active' }],
            ambassadors: [{ id: 1, name: 'Sales Agent', employee_id: 'E-1' }], currentAmbassadorId: 1,
            isSuperAdmin: true, owner: { id: 9, name: 'Owner', phone: '01711000001', email: null },
        });
        expectCleanRender(out);
        expect(out.html).toContain('Owner sign-in');
        expect(out.html).toContain('Add a branch');
        expect(out.html).toContain('Ambassador');
        expect(out.html).not.toContain('Business type');
        expect(out.html).not.toContain('Sales mode');
    });

    it('Edit renders a branch that follows its parent, without the branch/ambassador/owner sections', async () => {
        const out = await render(ShopsEdit, {
            shop: branchShop, features: [], shopFeatureKeys: [],
            parentShopInfo: { id: 5, name: 'রহমান জুয়েলার্স', subscription_expiry: '2026-12-01' },
            branches: null, ambassadors: null, currentAmbassadorId: null, isSuperAdmin: false, owner: null,
        });
        expectCleanRender(out);
        expect(out.html).toContain('Branch');
        expect(out.html).toContain('2026-12-01');
        expect(out.html).not.toContain('Add a branch');
        expect(out.html).not.toContain('Owner sign-in');
    });

    it('Edit warns when "Active" is saved with an expiry that has already passed', async () => {
        const out = await render(ShopsEdit, {
            shop: { ...mainShop, subscription_start: '2020-01-01', subscription_expiry: '2020-02-01' }, features: [], shopFeatureKeys: [],
            branches: [], isSuperAdmin: false,
        });
        expectCleanRender(out);
        expect(out.html).toContain('has already passed');
    });

    it('Index renders paying, trial and branch rows and the exact revenue figure', async () => {
        const row = (o) => ({ phone: '01700000000', plan: 'monthly', account_type: 'paid', monthly_fee: '1500.00', users_count: 2, status: 'active', subscription_expiry: '2099-01-01', days_left: 30, is_active: true, parent_shop_id: null, ...o });
        const out = await render(ShopsIndex, {
            shops: [row({ id: 1, name: 'Alpha' }), row({ id: 2, name: 'Beta', monthly_fee: '1499.99' }), row({ id: 3, name: 'Gamma', account_type: 'trial' }), row({ id: 4, name: 'Branch of Alpha', parent_shop_id: 1, monthly_fee: null, is_active: false, status: 'inactive', days_left: null })],
        });
        expectCleanRender(out);
        // paid + active: 1500.00 + 1499.99 = 2,999.99 — summed in paisa, never as floats
        expect(out.html).toContain('2,999.99');
        expect(out.html).toContain('Alpha');
        // every account type is listed by default (a demo or trial business must never be hidden from the administrator);
        // the revenue figure above still counts paid, active businesses only
        expect(out.html).toContain('Gamma');
    });

    it('Index renders an empty list', async () => {
        const out = await render(ShopsIndex, { shops: [] });
        expectCleanRender(out);
        expect(out.html).toContain('No businesses match this filter');
    });

    const base = { shop: { ...mainShop, features: [mortgage], branches: [] }, users: [{ id: 9, name: 'Owner', phone: '01711000001', email: null, role: 'owner', created_at: '2026-11-01T00:00:00.000000Z' }], subscription: { expiry: '2026-12-01', days_left: 12, is_active: true, follows_parent: false }, hasFinancialHistory: false, isSuperAdmin: true };

    it('Show offers deletion of a never-used business to a super admin, with name confirmation', async () => {
        const out = await render(ShopsShow, base);
        expectCleanRender(out);
        expect(out.html).toContain('Delete this business');
        expect(out.html).toContain('12 days left');
    });

    it('Show never offers deletion once records exist — only deactivation', async () => {
        const out = await render(ShopsShow, { ...base, hasFinancialHistory: true });
        expectCleanRender(out);
        expect(out.html).toContain('never deleted');
        expect(out.html).toContain('Deactivate business');
        expect(out.html).not.toContain('Delete this business');
    });

    it('Show tells the admin to remove branches first, and hides deletion from a support admin', async () => {
        const withBranches = await render(ShopsShow, { ...base, shop: { ...base.shop, branches: [{ id: 6, name: 'Branch', area: null, status: 'active' }] } });
        expectCleanRender(withBranches);
        expect(withBranches.html).toContain('still has branches');
        expect(withBranches.html).not.toContain('Delete this business');

        const support = await render(ShopsShow, { ...base, isSuperAdmin: false });
        expectCleanRender(support);
        expect(support.html).toContain('Only a super administrator can delete');
        expect(support.html).not.toContain('Delete this business');
    });

    it('Show renders a branch billed with its parent', async () => {
        const out = await render(ShopsShow, { ...base, shop: { ...base.shop, ...branchShop, features: [], branches: [] }, subscription: { expiry: '2026-12-01', days_left: 1, is_active: true, follows_parent: true } });
        expectCleanRender(out);
        expect(out.html).toContain('Billed with its main business');
    });
});

describe('admin: other pages that were reworked', () => {
    it('Features', async () => {
        const out = await render(FeaturesIndex, { features: [mortgage] });
        expectCleanRender(out);
        expect(out.html).not.toContain('Recommended for');
        expect((await render(FeaturesIndex, { features: [] })).warnings).toEqual([]);
    });

    it('Site settings has only the logo and reminder cards', async () => {
        const out = await render(SiteSettingsEdit, { setting: { logo_url: null, reminder_days: 3 } });
        expectCleanRender(out);
        expect(out.html).toContain('Subscription reminder');
        // the cards that controlled features this product does not have (public sign-up, landing page, app-store link)
        expect(out.html).not.toMatch(/Public Self-Signup|Landing Page WhatsApp|App Download|Play Store URL/);
    });

    it('System health', async () => {
        const out = await render(SystemHealthIndex, {
            db: { ok: true, error: null }, recentErrors: [], incidents: [], disk: { free_gb: 12.5, used_percent: 40, total_gb: 100 },
            appUsage: { total_mb: 1234, db_mb: 200, file_mb: 1034 }, php_version: '8.2', laravel_version: '12', queue_connection: 'database', app_env: 'local', app_debug: false,
        });
        expectCleanRender(out);
    });

    it('Ambassadors list and detail (no sign-up links)', async () => {
        const a = { id: 1, name: 'Sales Agent', employee_id: 'E-1', phone: '01700000000', email: null, referral_code: 'SALES1' };
        const list = await render(AmbassadorsIndex, { ambassadors: [a], shops: [{ id: 5, name: 'রহমান জুয়েলার্স' }] });
        expectCleanRender(list);
        expect(list.html).not.toContain('Copy link');

        const detail = await render(AmbassadorsShow, {
            ambassador: { ...a, note: null, one_time_bonus: '500.00', recurring_percent: '10.00', status: 'active' },
            broughtShops: [], currentShops: [], commissions: [], monthly: [], allShops: [],
        });
        expect(detail.warnings).toEqual([]);
        expect(detail.html).toContain('SALES1');
        expect(detail.html).not.toContain('Signup link');
    });
});
