<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import ProductThumb from '@/Components/ui/ProductThumb.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import Pagination from '@/Components/Pagination.vue';
import ReceiveItemForm from '@/Components/inventory/ReceiveItemForm.vue';
import CategoryManager from '@/Components/inventory/CategoryManager.vue';
import ItemStatusBadge from '@/Components/inventory/ItemStatusBadge.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { formatPlain } from '@/support/format';

/**
 * Jewellery stock. Everything shown arrives from the server as exact strings: weights in grams plus the jeweller's words
 * (bhori/ana/ratti/point). The browser never converts a unit and never does arithmetic on a weight.
 */
const props = defineProps({
    items: Object, filters: Object, totals: Object, categories: Array, purities: Array, branches: Array,
    actingShopId: Number, can: Object, nextTag: String, receive: { type: Boolean, default: false },
    suppliers: { type: Array, default: () => [] },
});
const { t, lang } = useI18n();
useFlashToast();

const receiving = ref(props.receive && props.can.manage);
const managingCategories = ref(false);
const f = reactive({
    status: props.filters?.status || '', category: props.filters?.category || '', purity: props.filters?.purity || '',
    branch: props.filters?.branch || '', q: props.filters?.q || '',
});
function apply() {
    const q = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('app.items.index'), q, { preserveState: true, replace: true });
}
let typing = null;
function onType() { clearTimeout(typing); typing = setTimeout(apply, 400); }

const catName = (c) => (c ? (lang.value === 'en' ? c.name_en : c.name_bn) : '—');
const purityName = (p) => (p ? (lang.value === 'en' ? p.label_en : p.label_bn) : '—');
const itemName = (i) => (lang.value === 'en' ? i.name_en || i.name_bn : i.name_bn || i.name_en);
const count = (n) => formatPlain(String(n), { lang: lang.value });
const statuses = ['in_stock', 'reserved', 'transferring', 'sold', 'written_off'];
</script>

<template>
    <Head :title="t('items.title')" />
    <AppLayout :title="t('items.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('items.title') }}</h1><p>{{ t('items.subtitle') }}</p></div>
            <div class="zj-actions">
                <Link v-if="can.print" :href="route('app.items.labels')" class="zj-btn">{{ t('items.labelsOpen') }}</Link>
                <button v-if="can.manage" type="button" class="zj-btn" @click="managingCategories = true">{{ t('items.categories') }}</button>
                <button v-if="can.manage" type="button" class="zj-btn zj-btn--primary" @click="receiving = true">{{ t('items.receive') }}</button>
            </div>
        </div>

        <!-- totals of what the filters show -->
        <div class="zj-grid cols-3" style="margin-bottom:14px">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('items.totals.count') }}</div><div class="zj-stat-v">{{ count(totals.count) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('items.net') }}</div><div class="zj-stat-v"><WeightText :weight="totals.net_weight" /></div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('items.fine') }}</div><div class="zj-stat-v"><WeightText :weight="totals.fine_weight" /></div></div>
        </div>

        <!-- filters -->
        <div class="zj-card" style="margin-bottom:14px">
            <div class="zj-card-b" style="padding-bottom:4px">
                <div class="zj-row">
                    <div class="zj-field"><input v-model="f.q" type="search" :placeholder="t('items.search')" :aria-label="t('items.search')" @input="onType"></div>
                    <div class="zj-field">
                        <select v-model="f.status" :aria-label="t('common.status')" @change="apply">
                            <option value="">{{ t('items.filter.onHand') }}</option>
                            <option value="all">{{ t('items.filter.all') }}</option>
                            <option v-for="s in statuses" :key="s" :value="s">{{ t('items.status.' + s) }}</option>
                        </select>
                    </div>
                    <div class="zj-field">
                        <select v-model="f.category" :aria-label="t('items.category')" @change="apply">
                            <option value="">{{ t('items.filter.allCategories') }}</option>
                            <option v-for="c in categories" :key="c.id" :value="c.id">{{ catName(c) }}</option>
                        </select>
                    </div>
                    <div class="zj-field">
                        <select v-model="f.purity" :aria-label="t('calc.purity')" @change="apply">
                            <option value="">{{ t('rates.allPurities') }}</option>
                            <option v-for="p in purities" :key="p.id" :value="p.id">{{ p.code }}</option>
                        </select>
                    </div>
                    <div v-if="branches.length > 1" class="zj-field">
                        <select v-model="f.branch" :aria-label="t('shell.branch')" @change="apply">
                            <option value="">{{ t('items.filter.thisBranch') }}</option>
                            <option value="all">{{ t('items.filter.allBranches') }}</option>
                            <option v-for="b in branches.filter((x) => x.id !== actingShopId)" :key="b.id" :value="b.id">{{ b.name }}</option>
                        </select>
                    </div>
                </div>
            </div>
        </div>

        <!-- desktop: table -->
        <div class="zj-card zj-only-wide">
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr>
                        <th>{{ t('items.tag') }}</th><th>{{ t('items.item') }}</th><th>{{ t('calc.purity') }}</th>
                        <th class="r">{{ t('items.gross') }}</th><th class="r">{{ t('items.net') }}</th><th class="r">{{ t('items.fine') }}</th><th>{{ t('common.status') }}</th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="i in items.data" :key="i.id">
                            <td><ProductThumb :src="i.photo" :alt="i.tag_no" :size="44" style="float:left;margin-right:8px" /><Link :href="route('app.items.show', i.id)"><b class="zj-num">{{ i.tag_no }}</b></Link><div v-if="i.branch && branches.length > 1" class="zj-hint">{{ i.branch.name }}</div></td>
                            <td>{{ catName(i.category) }}<div class="zj-hint">{{ itemName(i) }}<span v-if="i.design_no"> · {{ i.design_no }}</span></div></td>
                            <td>{{ i.purity?.code }}</td>
                            <td class="r"><WeightText :weight="i.gross" /></td>
                            <td class="r"><WeightText :weight="i.net" /></td>
                            <td class="r"><WeightText :weight="i.fine" /></td>
                            <td><ItemStatusBadge :status="i.status" /></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="!items.data.length" class="zj-empty"><b>{{ t('items.none') }}</b>{{ t('items.noneHelp') }}</div>
        </div>

        <!-- phone: cards -->
        <div class="zj-only-narrow">
            <div v-if="!items.data.length" class="zj-card zj-empty"><b>{{ t('items.none') }}</b>{{ t('items.noneHelp') }}</div>
            <Link v-for="i in items.data" :key="i.id" :href="route('app.items.show', i.id)" class="zj-card" style="display:block;padding:12px 14px;margin-bottom:10px;text-decoration:none;color:inherit">
                <div style="display:flex;align-items:center;gap:8px">
                    <ProductThumb :src="i.photo" :alt="i.tag_no" />
                    <b class="zj-num">{{ i.tag_no }}</b><span class="zj-badge">{{ i.purity?.code }}</span>
                    <span style="margin-left:auto"><ItemStatusBadge :status="i.status" /></span>
                </div>
                <div style="margin-top:2px">{{ catName(i.category) }}<span v-if="itemName(i)" class="zj-muted"> · {{ itemName(i) }}</span></div>
                <div style="display:flex;gap:16px;margin-top:6px;font-size:13px">
                    <span><span class="zj-muted">{{ t('items.net') }}</span><br><WeightText :weight="i.net" compact /></span>
                    <span><span class="zj-muted">{{ t('items.fine') }}</span><br><WeightText :weight="i.fine" compact /></span>
                </div>
            </Link>
        </div>

        <Pagination :links="items.links" />

        <Sheet v-model="receiving" :title="t('items.receive')" wide>
            <ReceiveItemForm :categories="categories" :purities="purities" :can-see-cost="can.seeCost" :next-tag="nextTag" :suppliers="suppliers || []" @done="receiving = false" />
        </Sheet>
        <Sheet v-model="managingCategories" :title="t('items.categories')">
            <CategoryManager :categories="categories" />
        </Sheet>
    </AppLayout>
</template>

<style scoped>
.zj-only-narrow { display: none; }
@media (max-width: 767px) {
    .zj-only-wide { display: none; }
    .zj-only-narrow { display: block; }
}
</style>
