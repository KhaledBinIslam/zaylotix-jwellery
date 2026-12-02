// Renders the customer / supplier pages with the REAL props dumped by tests/Feature/Tools/DumpPartiesPropsTest.php.
// Skipped unless INERTIA_FIXTURES points at the dumped folder. Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import CustomersIndex from '@/Pages/App/Customers/Index.vue';
import CustomersShow from '@/Pages/App/Customers/Show.vue';
import SuppliersIndex from '@/Pages/App/Suppliers/Index.vue';
import PartyForm from '@/Components/parties/PartyForm.vue';

vi.mock('@inertiajs/vue3', () => import('./support/inertiaMock.js'));

const dir = process.env.INERTIA_FIXTURES;
const load = (name) => JSON.parse(readFileSync(join(dir, `${name}.json`), 'utf8'));

async function render(component, props, shared) {
    setPageProps(shared);
    const declared = Object.keys(component.props || {});
    const passed = Object.fromEntries(Object.entries(props).filter(([k]) => declared.includes(k)));
    const warnings = [];
    const app = createSSRApp(component, passed);
    app.config.warnHandler = (msg) => warnings.push(msg);
    app.config.globalProperties.route = globalThis.route;
    const html = await renderToString(app);
    return { html, warnings };
}

function clean({ html, warnings }) {
    expect(warnings).toEqual([]);
    expect(html).not.toMatch(/undefined|NaN|\[object Object\]/);
    expect(html.length).toBeGreaterThan(300);
}

describe.skipIf(!dir || !existsSync(dir))('customer / supplier pages render with the real controller props', () => {
    const cases = [
        ['App_Customers_Index', CustomersIndex, ['আব্দুর রহিম', 'ফাতেমা বেগম', 'পুরনো গ্রাহক', 'গ্রাহক']],
        ['App_Customers_Index_Duplicate', CustomersIndex, ['আব্দুর রহিম']],
        ['App_Customers_Show', CustomersShow, ['আব্দুর রহিম', 'Abdur Rahim', '১৯৯০১২৩৪৫৬৭৮৯', '১,৫০,০০০.০০', 'বিশেষ ক্রেতা', 'আন্দরকিল্লা']],
        ['App_Suppliers_Index', SuppliersIndex, ['স্বর্ণ মহাজন', 'Gold Mahajan', 'সরবরাহকারী (মহাজন)']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const page = load(name);
            const out = await render(component, page.props, page.props);
            clean(out);
            for (const text of mustShow) expect(out.html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('the customer list never carries the NID, and the supplier list does not list customers', async () => {
        const customers = load('App_Customers_Index');
        expect(JSON.stringify(customers.props)).not.toContain('1990123456789');
        const suppliers = await render(SuppliersIndex, load('App_Suppliers_Index').props, load('App_Suppliers_Index').props);
        expect(suppliers.html).not.toContain('ফাতেমা বেগম');
    });

    it('the add/edit form renders for a new record, an existing one and with a duplicate warning', async () => {
        const index = load('App_Customers_Index');
        const dup = load('App_Customers_Index_Duplicate').props.duplicates;
        expect(dup.matches.length).toBeGreaterThan(0);

        const blank = await render(PartyForm, { role: 'customer', party: null, duplicates: null }, index.props);
        clean(blank);
        expect(blank.html).toContain('জাতীয় পরিচয়পত্র');

        const row = index.props.parties.data.find((p) => p.has_nid);
        const edit = await render(PartyForm, { role: 'supplier', party: row, duplicates: dup }, index.props);
        clean(edit);
        expect(edit.html).toContain('আব্দুর রহিম');
        expect(edit.html).toContain('ইনি গ্রাহকও');
    });
});
