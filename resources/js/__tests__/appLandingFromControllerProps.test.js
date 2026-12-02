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

    it('renders in Bangla with headings and a labelled sign-in form', async () => {
        const html = await render('bn');
        expect(html).toMatch(/<h1[^>]*>আপনার জুয়েলারি দোকানের পুরো হিসাব, এক জায়গায়<\/h1>/);
        expect(html).toContain('আপনার অ্যাকাউন্টে লগইন করুন');
        expect(html).toContain('যা যা করা যায়');
        expect(html).toContain('কীভাবে শুরু করবেন');
        expect(html).toContain('অ্যাকাউন্ট দরকার? আপনার ব্যবসার অ্যাডমিনের সাথে যোগাযোগ করুন');
        expect(html).toContain('প্ল্যাটফর্ম অ্যাডমিন');
        expect(html).toContain('মোবাইল নম্বর / ইমেইল');
        expectForm(html);
    });

    it('renders in English', async () => {
        const html = await render('en');
        expect(html).toMatch(/<h1[^>]*>Your whole jewellery shop, in one place<\/h1>/);
        expect(html).toContain('Sign in to your account');
        expect(html).toContain('What you can do');
        expect(html).toContain('How it works');
        expect(html).toContain('Mobile number / email');
        expect(html).toContain('A Zaylotix product');
        expectForm(html);
    });
});
