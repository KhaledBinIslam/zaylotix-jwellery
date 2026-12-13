// Renders the shop-app pages with the REAL props captured from the controllers (see
// tests/Feature/Tools/DumpInertiaPropsTest.php for how to produce them and why). Skipped unless INERTIA_FIXTURES
// points at the dumped folder. Add every new shop-app page here AND to the dump tool in the change that creates it.
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import Login from '@/Pages/App/Auth/Login.vue';
import Home from '@/Pages/App/Home.vue';
import Rates from '@/Pages/App/Rates/Index.vue';
import Calculator from '@/Pages/App/Calculator/Index.vue';
import Converter from '@/Pages/App/Converter/Index.vue';
import Staff from '@/Pages/App/Staff/Index.vue';
import Settings from '@/Pages/App/Settings/Index.vue';
import Activity from '@/Pages/App/Activity/Index.vue';

vi.mock('@inertiajs/vue3', () => import('./support/inertiaMock.js'));

const dir = process.env.INERTIA_FIXTURES;
const pages = [
    ['App_Auth_Login', Login], ['App_Home', Home], ['App_Rates_Index', Rates], ['App_Calculator_Index', Calculator],
    ['App_Converter_Index', Converter],
    ['App_Staff_Index', Staff], ['App_Settings_Index', Settings], ['App_Activity_Index', Activity],
];

describe.skipIf(!dir || !existsSync(dir))('shop-app pages render with the real controller props', () => {
    for (const [name, component] of pages) {
        it(name, async () => {
            const page = JSON.parse(readFileSync(join(dir, `${name}.json`), 'utf8'));
            setPageProps(page.props);

            // pass only what the page declares, exactly like the page's own contract
            const declared = Object.keys(component.props || {});
            const props = Object.fromEntries(Object.entries(page.props).filter(([k]) => declared.includes(k)));

            const warnings = [];
            const app = createSSRApp(component, props);
            app.config.warnHandler = (msg) => warnings.push(msg);
            app.config.globalProperties.route = globalThis.route;
            const html = await renderToString(app);

            expect(warnings).toEqual([]);
            expect(html).not.toMatch(/undefined|NaN|\[object Object\]/);
            expect(html.length).toBeGreaterThan(300);

            // and it shows the real data, not an empty shell
            const mustShow = {
                // the tile (value, trend) and the top-bar chip both come from the real rate book
                App_Home: ['রহমান জুয়েলার্স', '৳১,১৮,৫০০', '০.৪২%', 'প্রতি ভরি'],
                App_Rates_Index: ['১,১৮,৫০০', '১,১২,৫০০'],
                App_Calculator_Index: ['২২ ক্যারেট'],
                App_Converter_Index: ['ক্যারেট কনভার্টার', '২২K'],
                App_Staff_Index: ['Karim'],
                App_Settings_Index: ['রহমান জুয়েলার্স'],
                App_Activity_Index: ['Updated 22K rate', 'Added staff Karim'],
                App_Auth_Login: [],
            }[name];
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }
});
