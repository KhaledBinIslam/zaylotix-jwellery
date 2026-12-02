// Renders the inventory pages with the REAL props captured from the controllers (tests/Feature/Tools/DumpInventoryPropsTest.php),
// and the forms that live inside sheets (a closed sheet renders nothing on the server, so they are rendered directly).
// Skipped unless INERTIA_FIXTURES points at the dumped folder. Fails on any Vue warning or undefined/NaN/[object Object].
import { describe, expect, it, vi } from 'vitest';
import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { createSSRApp } from 'vue';
import { renderToString } from 'vue/server-renderer';
import { setPageProps } from './support/inertiaMock.js';

import ItemsIndex from '@/Pages/App/Items/Index.vue';
import ItemsShow from '@/Pages/App/Items/Show.vue';
import ItemsLabels from '@/Pages/App/Items/Labels.vue';
import TransfersIndex from '@/Pages/App/Transfers/Index.vue';
import ReceiveItemForm from '@/Components/inventory/ReceiveItemForm.vue';
import AdjustmentForm from '@/Components/inventory/AdjustmentForm.vue';
import TransferForm from '@/Components/inventory/TransferForm.vue';
import WriteOffForm from '@/Components/inventory/WriteOffForm.vue';
import CategoryManager from '@/Components/inventory/CategoryManager.vue';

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

describe.skipIf(!dir || !existsSync(dir))('inventory pages render with the real controller props', () => {
    const cases = [
        ['App_Items_Index', ItemsIndex, ['১১.৬৬৪ গ্রাম', 'সোনার আংটি', '000001', 'বদলির পথে', 'বিক্রি হয়েছে']],
        ['App_Items_Show', ItemsShow, ['সংশোধনের অনুরোধ', '২৭.৪ গ্রাম', 'স্টকের ইতিহাস', 'স্টকে তোলা হয়েছে']],
        ['App_Items_Show_Owner', ItemsShow, ['৯৫,০০০.০০', 'আজকের রেটে আনুমানিক দাম', '১,২৯,৮০০.০০', '১ ভরি']],
        ['App_Items_Labels', ItemsLabels, ['ট্যাগ লেবেল প্রিন্ট', 'কোনো নির্দিষ্ট লেবেল প্রিন্টারে পরীক্ষা করা হয়নি', '000001']],
        ['App_Transfers_Index', TransfersIndex, ['পাঠানো', 'মিরপুরে পাঠান', '000005']],
        ['App_Transfers_Index_Incoming', TransfersIndex, ['আসছে', '000005']],
    ];
    for (const [name, component, mustShow] of cases) {
        it(name, async () => {
            const page = load(name);
            const html = await render(component, declared(component, page), page.props);
            for (const text of mustShow) expect(html, `${name} should contain ${text}`).toContain(text);
        });
    }

    it('the owner never sees another business\'s cost on a user without the permission (Show for a checker has no cost row)', async () => {
        const page = load('App_Items_Show');
        expect(page.props.item.cost_price).toBeUndefined();
        expect(page.props.can.seeCost).toBe(false);
    });

    it('English renders too, with the estimate and the grams unchanged', async () => {
        const page = load('App_Items_Show_Owner');
        const html = await render(ItemsShow, declared(ItemsShow, page), page.props, 'en');
        expect(html).toContain('Estimated price at today');
        expect(html).toContain('11.664 g');
        expect(html).toContain('1 bhori');
    });

    it('an item at another branch is read-only with a "switch branch" hint', async () => {
        const page = load('App_Items_Show_Owner');
        const props = { ...declared(ItemsShow, page), here: false };
        const html = await render(ItemsShow, props, page.props);
        expect(html).toContain('এই গহনা এখন');
        expect(html).not.toContain('অবলোপন</button>');
    });

    it('the forms inside the sheets render', async () => {
        const index = load('App_Items_Index');
        const show = load('App_Items_Show_Owner');
        const receive = await render(ReceiveItemForm, { categories: index.props.categories, purities: index.props.purities, canSeeCost: true, nextTag: index.props.nextTag }, index.props);
        expect(receive).toContain('গহনা সংরক্ষণ করুন');
        expect(receive).toContain('২২ ক্যারেট');
        expect(receive).not.toContain('সনাতন'); // unconfigured/inactive purities are not offered
        expect(await render(AdjustmentForm, { item: show.props.item, purities: show.props.purities, canSeeCost: true }, show.props)).toContain('অনুরোধ জমা দিন');
        expect(await render(TransferForm, { item: show.props.item, targets: show.props.targets }, show.props)).toContain('গন্তব্য শাখা');
        expect(await render(TransferForm, { item: show.props.item, targets: [] }, show.props)).toContain('অন্য কোনো সক্রিয় শাখা নেই');
        expect(await render(WriteOffForm, { item: show.props.item }, show.props)).toContain('অবলোপন করুন');
        expect(await render(CategoryManager, { categories: index.props.categories }, index.props)).toContain('আংটি');
    });
});
