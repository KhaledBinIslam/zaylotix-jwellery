<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney } from '@/support/format';

/**
 * Ornament price labels. BROWSER PRINT only: a sheet of labels with a Code 128 barcode (jsbarcode, SVG) and the
 * browser's print dialog. Not tested with any particular label printer; paper size is chosen in the print dialog.
 */
const props = defineProps({ labels: Array, copies: Number, shopName: String });
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const copies = ref(props.copies || 1);
const sheet = ref(null);
const all = computed(() => props.labels.flatMap((l) => Array.from({ length: Math.min(50, Math.max(1, copies.value)) }, (_, i) => ({ ...l, key: `${l.id}-${i}` }))));

async function draw() {
    const { default: JsBarcode } = await import('jsbarcode');
    for (const svg of sheet.value?.querySelectorAll('svg[data-code]') ?? []) {
        try {
            JsBarcode(svg, svg.dataset.code, { format: 'CODE128', displayValue: false, margin: 4, width: 2, height: 40 });
            svg.setAttribute('viewBox', `0 0 ${svg.getAttribute('width')} ${svg.getAttribute('height')}`);
            svg.removeAttribute('width');
            svg.removeAttribute('height');
        } catch {
            svg.closest('.orn-lbl')?.classList.add('is-nocode');
        }
    }
}
onMounted(draw);
async function print() { await nextTick(); await draw(); window.print(); }
</script>

<template>
    <Head :title="t('orn.labelsTitle')" />
    <AppLayout :title="t('orn.labelsTitle')">
        <div class="zj-pagehead no-print">
            <div><h1>{{ t('orn.labelsTitle') }}</h1><p>{{ t('orn.labelsHelp') }}</p></div>
            <div class="zj-actions">
                <Link :href="route('app.ornaments.index')" class="zj-btn">{{ t('orn.back') }}</Link>
                <label class="zj-field" style="display:flex;gap:6px;align-items:center">{{ t('orn.copies') }}
                    <select v-model.number="copies"><option v-for="n in [1, 2, 3, 4, 5, 10, 20]" :key="n" :value="n">{{ n }}</option></select>
                </label>
                <button type="button" class="zj-btn zj-btn--primary" @click="print">{{ t('orn.print') }}</button>
            </div>
        </div>
        <div ref="sheet" class="orn-sheet">
            <div v-for="l in all" :key="l.key" class="orn-lbl">
                <div class="orn-shop">{{ shopName }}</div>
                <div class="orn-name">{{ l.name }}</div>
                <svg :data-code="l.barcode" aria-hidden="true" />
                <div class="orn-meta"><span class="zj-num">{{ l.code }}</span> <b class="zj-num">{{ money(l.sale_price) }}</b></div>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
.orn-sheet { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 8px; }
.orn-lbl { border: 1px dashed #bbb; padding: 6px; text-align: center; break-inside: avoid; font-size: 12px; }
.orn-lbl svg { width: 100%; height: 40px; }
.orn-shop { font-size: 10px; }
.orn-name { font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
@media print { .no-print { display: none !important; } .orn-lbl { border-color: #ddd; } }
</style>
