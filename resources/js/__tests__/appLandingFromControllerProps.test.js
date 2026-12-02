// Renders the public home page with the REAL props captured from the controller
// (tests/Feature/Tools/DumpLandingPropsTest.php). Skipped unless INERTIA_FIXTURES points at the dumped folder.
// Fails on any Vue warning or undefined/NaN/[object Object], and on any business data reaching the props.
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import Landing from '@/Pages/App/Landing.vue';
import landing from '../lang/landing.js';

vi.mock('@inertiajs/vue3', () => import('./support/inertiaMock.js'));

const dir = process.env.INERTIA_FIXTURES;
const load = () => JSON.parse(readFileSync(join(dir, 'App_Landing.json'), 'utf8'));

async function render(lang) {
    const page = load();
    setPageProps(page.props);
    const store = { zaylotix_lang: lang };
    globalThis.localStorage = { getItem: (k) => store[k] ?? null, setItem: (k, v) => { store[k] = v; } };
    const props = Object.fromEntries(Object.entries(page.props).filter(([k]) => Object.keys(Landing.props || {}).includes(k)));
    const warnings = [];
    const app = createSSRApp(Landing, props);
    app.config.warnHandler = (msg) => warnings.push(msg);
    app.config.globalProperties.route = globalThis.route;
    const html = await renderToString(app);
    delete globalThis.localStorage;
    expect(warnings).toEqual([]);
    expect(html).not.toMatch(/undefined|NaN|\[object Object\]/);
    return html;
}

function expectForm(html) {
    expect(html).toMatch(/<label for="lp-login"[^>]*>[^<]+<\/label>/);
    expect(html).toMatch(/<input id="lp-login"/);
    expect(html).toMatch(/<label for="lp-password"[^>]*>[^<]+<\/label>/);
    expect(html).toMatch(/<input id="lp-password"[^>]*type="password"/);
    expect(html).toContain('type="checkbox"');
    expect(html).toContain('href="/admin/login"');
    expect(html).toContain('type="submit"');
}

describe.skipIf(!dir || !existsSync(join(dir || '.', 'App_Landing.json')))('landing page renders with the real controller props', () => {
    it('carries no business data', () => {
        const page = load();
        expect(page.component).toBe('App/Landing');
        expect(JSON.stringify(page)).not.toContain('DUMP-PRIVATE-SHOP');
        expect(page.props.subscriptionExpired).toBe(false);
    });

    const L = (key, lang) => landing[key][lang].replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    const esc = (s) => s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const SECTION_HEADINGS = [
        'landing.features.title', 'landing.rate.title', 'landing.pos.title', 'landing.inv.title', 'landing.purchase.title',
        'landing.mfg.title', 'landing.cust.title', 'landing.reports.title', 'landing.mobile.title', 'landing.why.title',
        'landing.faq.title', 'landing.cta.title', 'landing.solutions.title', 'landing.notyet.title', 'landing.contact.title',
    ];
    const NAV = ['home', 'features', 'goldRate', 'solutions', 'reports', 'contact'];

    function expectPage(html, lang) {
        expect(html).toMatch(new RegExp(`<h1[^>]*>${esc(L('landing.hero.title', lang))}</h1>`));
        for (const key of SECTION_HEADINGS) expect(html, key).toMatch(new RegExp(`<h2[^>]*>${esc(L(key, lang))}</h2>`));
        for (let n = 1; n <= 5; n++) expect(html).toContain(L(`landing.faq.q${n}`, lang));

        const nav = html.match(/<nav id="lp-nav"[\s\S]*?<\/nav>/)[0];
        const labels = [...nav.matchAll(/<a [^>]*>([^<]+)<\/a>/g)].map((m) => m[1]);
        expect(labels).toEqual(NAV.map((k) => L(`landing.nav.${k}`, lang)));
        expect(nav).not.toMatch(/Pricing|দাম|প্রাইসিং/);
        expect(html).not.toMatch(/Pricing/);

        expect(html).toContain('href="tel:+8801979894356"');
        expect(html).toContain('href="mailto:info@zaylotix.com"');
        expect(html).toContain(`href="https://wa.me/8801979894356?text=${encodeURIComponent(landing['landing.contact.waMessage'][lang])}"`);
        expect(html).toContain('id="not-yet"');
        expect(html).toContain('বাং');
        expect(html).toContain('>EN<');
        expect(html).toContain('aria-controls="lp-nav"');
        expect(html).not.toMatch(/hero\.jpg/); // no photo file in the fixtures -> no image tag
        expect(html).not.toMatch(/ZaylotixMark|#1FA463|#F26A1B/i);
        expect(html).toContain(L('landing.form.title', lang));
        expect(html).toContain(L('landing.form.adminLink', lang));
        expectForm(html);
    }

    it('renders in Bangla with all sections, the six-item nav and a labelled sign-in form', async () => {
        const html = await render('bn');
        expectPage(html, 'bn');
        expect(html).toContain('মোবাইল নম্বর / ইমেইল');
    });

    it('renders in English', async () => {
        const html = await render('en');
        expectPage(html, 'en');
        expect(html).toContain('Mobile number / email');
        expect(html).toContain('Sign in to your account');
    });
});