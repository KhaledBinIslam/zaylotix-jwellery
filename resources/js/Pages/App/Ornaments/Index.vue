<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import ProductThumb from '@/Components/ui/ProductThumb.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import Pagination from '@/Components/Pagination.vue';
import OrnamentProductForm from '@/Components/ornaments/OrnamentProductForm.vue';
import OrnamentReceiveForm from '@/Components/ornaments/OrnamentReceiveForm.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { formatMoney, formatPlain } from '@/support/format';

/**
 * Ornament stock (sold by the piece). Every figure — quantities, totals, stock value at cost and at sale price — is computed
 * by the server as an exact string; the browser only formats it. The list is paginated on the server (30 a page) so it
 * stays fast with thousands of products.
 */
const props = defineProps({
    products: Object, filters: Object, categories: Array, totals: Object, branch: String, branches: Array,
    suppliers: { type: Array, default: () => [] }, can: Object,
});
const { t, lang } = useI18n();
useFlashToast();

const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const count = (n) => formatPlain(String(n), { lang: lang.value });
const name = (p) => (lang.value === 'en' ? p.name_en || p.name_bn : p.name_bn);

const f = reactive({ q: props.filters?.q || '', category: props.filters?.category || '', low: !!props.filters?.low, inactive: !!props.filters?.inactive });
function apply() {
    const q = { q: f.q, category: f.category, low: f.low ? '1' : '', inactive: f.inactive ? '1' : '' };
    router.get(route('app.ornaments.index'), Object.fromEntries(Object.entries(q).filter(([, v]) => v !== '')), { preserveState: true, replace: true });
}
let typing = null;
function onType() { clearTimeout(typing); typing = setTimeout(apply, 400); }

const adding = ref(false);
const receiving = ref(null);
const selected = ref([]);
const labelsHref = computed(() => (selected.value.length ? route('app.ornaments.labels', { ids: selected.value }) : null));
function toggle(id) { selected.value = selected.value.includes(id) ? selected.value.filter((x) => x !== id) : [...selected.value, id]; }
</script>

<template>
    <Head :title="t('orn.title')" />
    <AppLayout :title="t('orn.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('orn.title') }}</h1><p>{{ t('orn.subtitle') }}</p><p class="zj-hint">{{ t('orn.branchNote', { branch }) }}</p></div>
            <div class="zj-actions">
                <Link v-if="can.labels && labelsHref" :href="labelsHref" class="zj-btn">{{ t('orn.labels') }} · {{ t('orn.selected', { n: count(selected.length) }) }}</Link>
                <button v-if="can.manage" type="button" class="zj-btn zj-btn--primary" @click="adding = true">{{ t('orn.add') }}</button>
            </div>
        </div>

        <div class="zj-grid cols-4" style="margin-bottom:14px">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('orn.totals.products') }}</div><div class="zj-stat-v zj-num">{{ count(totals.products) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('orn.totals.pieces') }}</div><div class="zj-stat-v zj-num">{{ count(totals.pieces) }}</div></div>
            <div v-if="totals.value_cost !== null" class="zj-card zj-stat"><div class="zj-stat-l">{{ t('orn.totals.valueCost') }}</div><div class="zj-stat-v zj-num">{{ money(totals.value_cost) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('orn.totals.valueSale') }}</div><div class="zj-stat-v zj-num">{{ money(totals.value_sale) }}</div></div>
            <div v-if="totals.low > 0" class="zj-card zj-stat"><div class="zj-stat-l">{{ t('orn.totals.low') }}</div><div class="zj-stat-v zj-num">{{ count(totals.low) }}</div></div>
        </div>

        <div class="zj-card" style="margin-bottom:14px">
            <div class="zj-card-b" style="padding-bottom:4px">
                <div class="zj-row">
                    <div class="zj-field"><input v-model="f.q" type="search" :placeholder="t('orn.search')" :aria-label="t('orn.search')" @input="onType"></div>
                    <div class="zj-field">
                        <select v-model="f.category" :aria-label="t('orn.category')" @change="apply">
                            <option value="">{{ t('orn.allCategories') }}</option>
                            <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
                        </select>
                    </div>
                    <label class="zj-field orn-check"><input v-model="f.low" type="checkbox" @change="apply"> {{ t('orn.lowOnly') }}</label>
                    <label class="zj-field orn-check"><input v-model="f.inactive" type="checkbox" @change="apply"> {{ t('orn.showInactive') }}</label>
                </div>
            </div>
        </div>

        <div v-if="!products.data.length" class="zj-card zj-empty"><b>{{ t('orn.none') }}</b>{{ can.manage ? t('orn.noneHelp') : '' }}</div>
        <div v-for="p in products.data" :key="p.id" class="zj-card orn-row">
            <input v-if="can.labels" type="checkbox" :checked="selected.includes(p.id)" :aria-label="t('orn.selectForLabels')" @change="toggle(p.id)">
            <ProductThumb :src="p.photo" :alt="name(p)" />
            <Link :href="route('app.ornaments.show', p.id)" class="orn-main">
                <div><b>{{ name(p) }}</b> <span class="zj-num zj-muted">{{ p.code }}</span> <span v-if="!p.is_active" class="zj-badge">{{ t('orn.inactive') }}</span></div>
                <div class="zj-hint">{{ p.category || '—' }} · {{ t('orn.pos.unitPrice') }} <span class="zj-num">{{ money(p.sale_price) }}</span><template v-if="p.cost_price !== null"> · {{ t('orn.costPrice') }} <span class="zj-num">{{ money(p.cost_price) }}</span></template></div>
            </Link>
            <div class="orn-qty">
                <b class="zj-num">{{ t('orn.pieces', { n: count(p.quantity) }) }}</b>
                <span v-if="p.low" class="zj-badge is-warn">{{ t('orn.low') }}</span>
                <button v-if="can.manage && p.is_active" type="button" class="zj-btn zj-btn--sm" @click="receiving = p">{{ t('orn.receive') }}</button>
            </div>
        </div>

        <Pagination :links="products.links" />

        <Sheet v-model="adding" :title="t('orn.add')">
            <OrnamentProductForm :categories="categories" :can-see-cost="can.seeCost" @done="adding = false" />
        </Sheet>
        <Sheet :model-value="receiving !== null" :title="receiving ? `${t('orn.receive')} — ${name(receiving)}` : t('orn.receive')" @update:model-value="(v) => { if (!v) receiving = null; }">
            <OrnamentReceiveForm v-if="receiving" :product="receiving" :suppliers="suppliers" @done="receiving = null" />
        </Sheet>
    </AppLayout>
</template>

<style scoped>
.orn-row { display: flex; align-items: center; gap: 10px; padding: 10px 14px; margin-bottom: 8px; }
.orn-main { flex: 1 1 auto; min-width: 0; text-decoration: none; color: inherit; }
.orn-qty { display: flex; flex-direction: column; align-items: flex-end; gap: 4px; }
.orn-check { display: flex; align-items: center; gap: 6px; }
</style>
