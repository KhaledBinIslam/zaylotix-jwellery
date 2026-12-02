<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, nextTick, reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { formatGrams } from '@/support/format';

/**
 * Tag labels. This is a BROWSER-PRINT page: it lays the chosen tags out as a sheet with a Code 128 barcode (drawn as SVG by
 * jsbarcode) and calls the browser's print dialog. It has not been tested with any particular label printer, and the page
 * says so; paper size and margins are chosen in the print dialog.
 */
const props = defineProps({ items: Object, filters: Object, categories: Array, purities: Array, preselected: Array, shopName: String });
const { t, lang } = useI18n();
useFlashToast();

const selected = ref([...props.preselected]);
const labels = ref([]);
const columns = ref(3);
const busy = ref(false);
const error = ref('');
const sheet = ref(null);
const f = reactive({ category: props.filters?.category || '', purity: props.filters?.purity || '', q: props.filters?.q || '' });

function apply() {
    const q = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('app.items.labels'), q, { preserveState: true, replace: true });
}
const pageIds = computed(() => props.items.data.map((i) => i.id));
const allOnPage = computed(() => pageIds.value.length > 0 && pageIds.value.every((id) => selected.value.includes(id)));
function togglePage() {
    selected.value = allOnPage.value
        ? selected.value.filter((id) => !pageIds.value.includes(id))
        : [...new Set([...selected.value, ...pageIds.value])];
}
const catName = (c) => (c ? (lang.value === 'en' ? c.name_en : c.name_bn) : '');

async function drawBarcodes() {
    const { default: JsBarcode } = await import('jsbarcode');
    for (const svg of sheet.value?.querySelectorAll('svg[data-code]') ?? []) {
        try {
            JsBarcode(svg, svg.dataset.code, { format: 'CODE128', displayValue: false, margin: 4, width: 2, height: 46 });
            // let the browser scale the drawing to the label width without changing the bar proportions
            svg.setAttribute('viewBox', `0 0 ${svg.getAttribute('width')} ${svg.getAttribute('height')}`);
            svg.removeAttribute('width');
            svg.removeAttribute('height');
        } catch {
            svg.closest('.zj-lbl')?.classList.add('is-nocode');
        }
    }
}

async function prepare() {
    if (!selected.value.length) return;
    busy.value = true;
    error.value = '';
    try {
        const { data } = await window.axios.post(route('app.items.labels.print'), { ids: selected.value });
        labels.value = data.labels;
        await nextTick();
        await drawBarcodes();
        window.print();
    } catch (e) {
        error.value = e.response?.data?.errors?.ids?.[0] || e.response?.data?.message || t('netErr.unavailable');
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <Head :title="t('items.labels.title')" />
    <AppLayout :title="t('items.labels.title')">
        <div class="zj-pagehead no-print">
            <div><h1>{{ t('items.labels.title') }}</h1><p>{{ t('items.labels.subtitle') }}</p></div>
            <div class="zj-actions"><Link :href="route('app.items.index')" class="zj-btn">{{ t('common.back') }}</Link></div>
        </div>

        <div class="zj-alert is-warn no-print" style="margin-bottom:14px">{{ t('items.labels.honest') }}</div>

        <div class="zj-card no-print" style="margin-bottom:14px">
            <div class="zj-card-b" style="padding-bottom:4px">
                <div class="zj-row">
                    <div class="zj-field"><input v-model="f.q" type="search" :placeholder="t('items.search')" @keyup.enter="apply"></div>
                    <div class="zj-field"><select v-model="f.category" @change="apply"><option value="">{{ t('items.filter.allCategories') }}</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ catName(c) }}</option></select></div>
                    <div class="zj-field"><select v-model="f.purity" @change="apply"><option value="">{{ t('rates.allPurities') }}</option><option v-for="p in purities" :key="p.id" :value="p.id">{{ p.code }}</option></select></div>
                    <div class="zj-field"><select v-model="columns" :aria-label="t('items.labels.perRow')"><option v-for="n in [2, 3, 4]" :key="n" :value="n">{{ t('items.labels.perRowN', { n }) }}</option></select></div>
                </div>
            </div>
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr>
                        <th style="width:40px"><input type="checkbox" :checked="allOnPage" :aria-label="t('staff.selectAll')" @change="togglePage"></th>
                        <th>{{ t('items.tag') }}</th><th>{{ t('items.item') }}</th><th>{{ t('calc.purity') }}</th><th class="r">{{ t('items.net') }}</th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="i in items.data" :key="i.id">
                            <td><input v-model="selected" type="checkbox" :value="i.id" :aria-label="i.tag_no"></td>
                            <td class="zj-num"><b>{{ i.tag_no }}</b></td>
                            <td>{{ catName(i.category) }}<span v-if="i.design_no" class="zj-hint"> · {{ i.design_no }}</span></td>
                            <td>{{ i.purity?.code }}</td>
                            <td class="r">{{ formatGrams(i.net.grams, { lang }) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="!items.data.length" class="zj-empty"><b>{{ t('items.none') }}</b></div>
        </div>
        <Pagination :links="items.links" class="no-print" />

        <div class="no-print" style="display:flex;gap:10px;align-items:center;margin-bottom:16px">
            <button type="button" class="zj-btn zj-btn--primary" :disabled="busy || !selected.length" @click="prepare">{{ t('items.labels.print', { n: selected.length }) }}</button>
            <button v-if="selected.length" type="button" class="zj-btn" @click="selected = []">{{ t('common.reset') }}</button>
        </div>
        <div v-if="error" class="zj-alert is-bad no-print" role="alert">{{ error }}</div>

        <!-- the printable sheet -->
        <div v-if="labels.length" ref="sheet" class="zj-lblsheet" :style="{ '--cols': columns }">
            <div v-for="l in labels" :key="l.id" class="zj-lbl">
                <div class="zj-lbl-top"><b>{{ shopName }}</b><span>{{ l.purity }}</span></div>
                <svg :data-code="l.barcode" preserveAspectRatio="xMidYMid meet" class="zj-lbl-bar" role="img" :aria-label="l.barcode" />
                <div class="zj-lbl-code">{{ l.barcode }}</div>
                <div class="zj-lbl-meta">
                    <span>{{ lang === 'en' ? l.category_en : l.category_bn }}</span>
                    <span class="zj-num">{{ t('items.gross') }} {{ formatGrams(l.gross, { lang }) }}</span>
                    <span class="zj-num">{{ t('items.net') }} {{ formatGrams(l.net, { lang }) }}</span>
                    <span v-if="l.design_no">{{ l.design_no }}</span>
                </div>
            </div>
        </div>
    </AppLayout>
</template>

<style>
@page { margin: 8mm; }
.zj-lblsheet { display: grid; grid-template-columns: repeat(var(--cols, 3), minmax(0, 1fr)); gap: 6px; }
.zj-lbl { border: 1px dashed var(--line2, #bbb); padding: 6px 8px; break-inside: avoid; background: #fff; color: #000; font-size: 11px; line-height: 1.3; overflow: hidden; }
.zj-lbl-top { display: flex; justify-content: space-between; gap: 6px; }
.zj-lbl-bar { display: block; width: 100%; height: 13mm; margin: 3px 0 1px; }
.zj-lbl.is-nocode .zj-lbl-bar { display: none; }
.zj-lbl-code { text-align: center; font-family: monospace; font-size: 12px; font-weight: 700; letter-spacing: 1px; }
.zj-lbl-meta { display: flex; flex-wrap: wrap; gap: 2px 8px; margin-top: 2px; }
@media print {
    body { background: #fff !important; }
    .zj-lbl { border-color: #999; }
}
</style>
