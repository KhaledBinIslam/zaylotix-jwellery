// Renders the Halkhata page and the WhatsApp Business settings page with the REAL props captured from the controllers
// (tests/Feature/Tools/DumpHalkhataPropsTest.php), and checks that the browser builds exactly the message text and
// wa.me link the server built. Skipped unless INERTIA_FIXTURES points at the dumped folder.
// Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';
import { renderMessage, waLink } from '@/support/halkhataMessage';

import HalkhataIndex from '@/Pages/App/Halkhata/Index.vue';
import SettingsWhatsapp from '@/Pages/App/Settings/Whatsapp.vue';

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

describe.skipIf(!dir || !existsSync(join(dir || '.', 'App_Halkhata_Index.json')))('halkhata pages render with the real controller props', () => {
    it('the halkhata dues list (Bangla)', async () => {
        const page = load('App_Halkhata_Index');
        const html = await render(HalkhataIndex, declared(HalkhataIndex, page), page.props);
        for (const text of ['হালখাতা ও গ্রাহক যোগাযোগ', 'রহিমা বেগম', '৳৪০,৮৪৯.৫০', 'করিম উদ্দিন', 'গ্রাম', 'মিরপুর শাখা', 'নির্বাচিতদের জন্য বার্তা তৈরি', 'কপি', 'WhatsApp Business সেটিংস', 'নাম বা ফোন খুঁজুন', 'মোট ']) {
            expect(html, text).toContain(text);
        }
        expect(html).not.toContain('EAAG');
    });

    it('the halkhata page in English', async () => {
        const page = load('App_Halkhata_Index');
        const html = await render(HalkhataIndex, declared(HalkhataIndex, page), page.props, 'en');
        for (const text of ['Halkhata &amp; customer messages', '৳40,849.50', 'Oldest due', 'Last message']) expect(html, text).toContain(text);
    });

    it('the WhatsApp Business settings page shows only the masked number, never the token', async () => {
        const page = load('App_Settings_Whatsapp');
        expect(JSON.stringify(page)).not.toContain('EAAG');
        const html = await render(SettingsWhatsapp, declared(SettingsWhatsapp, page), page.props);
        for (const text of ['WhatsApp Business সংযোগ', 'সংযুক্ত', '1098', 'ঈদ বার্তা', 'due_reminder', 'আসল Meta সার্ভারের বিরুদ্ধে পরীক্ষা করা হয়নি']) expect(html, text).toContain(text);
        const en = await render(SettingsWhatsapp, declared(SettingsWhatsapp, page), page.props, 'en');
        expect(en).toContain('Saved message templates');
    });

    it('the browser builds exactly the text and wa.me link the server built', () => {
        const page = load('App_Halkhata_Index');
        const rows = [...page.props.dues, ...page.props.occasions];
        const parity = load('Halkhata_Parity');
        expect(parity.length).toBe(2);
        for (const p of parity) {
            const row = rows.find((r) => r.party_id === p.party_id);
            const text = renderMessage(p.template, { name: row.name, due: row.due_text[p.lang], shop: page.props.shopName[p.lang] });
            expect(text).toBe(p.text);
            expect(waLink(row.wa_phone, text)).toBe(p.wa_link);
            expect(p.wa_link).toMatch(/^https:\/\/wa\.me\/8801\d{9}\?text=[A-Za-z0-9%\-_.~]+$/);
        }
    });
});
