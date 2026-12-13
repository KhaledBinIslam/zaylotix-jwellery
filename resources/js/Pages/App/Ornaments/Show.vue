<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import PhotoCard from '@/Components/ui/PhotoCard.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import Pagination from '@/Components/Pagination.vue';
import OrnamentProductForm from '@/Components/ornaments/OrnamentProductForm.vue';
import OrnamentReceiveForm from '@/Components/ornaments/OrnamentReceiveForm.vue';
import OrnamentAdjustForm from '@/Components/ornaments/OrnamentAdjustForm.vue';
import OrnamentTransferForm from '@/Components/ornaments/OrnamentTransferForm.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { formatMoney, formatPlain } from '@/support/format';

/** One ornament: this branch's quantity, stock per branch, and its append-only movement history (newest first). */
const props = defineProps({
    product: Object, stocks: Array, movements: Object, branches: Array, categories: Array,
    suppliers: { type: Array, default: () => [] }, can: Object,
});
const { t, lang } = useI18n();
useFlashToast();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const count = (n) => formatPlain(String(n), { lang: lang.value });
const signed = (n) => (n > 0 ? `+${count(n)}` : `−${count(-n)}`);
const sheet = ref('');
const close = () => { sheet.value = ''; };
</script>

<template>
    <Head :title="product.name_bn" />
    <AppLayout :title="t('orn.title')">
        <div class="zj-pagehead">
            <div>
                <h1>{{ lang === 'en' ? product.name_en || product.name_bn : product.name_bn }}</h1>
                <p><span class="zj-num">{{ product.code }}</span> · {{ product.category || '—' }} <span v-if="!product.is_active" class="zj-badge">{{ t('orn.inactive') }}</span></p>
            </div>
            <div class="zj-actions">
                <Link :href="route('app.ornaments.index')" class="zj-btn">{{ t('orn.back') }}</Link>
                <Link v-if="can.labels" :href="route('app.ornaments.labels', { ids: [product.id] })" class="zj-btn">{{ t('orn.labels') }}</Link>
            </div>
        </div>

        <PhotoCard :photo="product.photo" :alt="product.code" :action="route('app.ornaments.photo.store', product.id)" :remove="route('app.ornaments.photo.destroy', product.id)" :can-edit="can.manage" />

        <div class="zj-grid cols-3" style="margin-bottom:14px">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('orn.inStockHere') }}</div><div class="zj-stat-v zj-num">{{ t('orn.pieces', { n: count(product.quantity) }) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('orn.salePrice') }}</div><div class="zj-stat-v zj-num">{{ money(product.sale_price) }}</div></div>
            <div v-if="product.cost_price !== null" class="zj-card zj-stat"><div class="zj-stat-l">{{ t('orn.costPrice') }}</div><div class="zj-stat-v zj-num">{{ money(product.cost_price) }}</div></div>
        </div>

        <div class="zj-actions" style="margin-bottom:14px;flex-wrap:wrap">
            <button v-if="can.manage && product.is_active" type="button" class="zj-btn zj-btn--primary" @click="sheet = 'receive'">{{ t('orn.receive') }}</button>
            <button v-if="can.adjust" type="button" class="zj-btn" @click="sheet = 'adjust'">{{ t('orn.adjust') }}</button>
            <button v-if="can.transfer && branches.length" type="button" class="zj-btn" @click="sheet = 'transfer'">{{ t('orn.transfer') }}</button>
            <button v-if="can.manage" type="button" class="zj-btn" @click="sheet = 'edit'">{{ t('orn.edit') }}</button>
        </div>

        <div v-if="stocks.length > 1" class="zj-card" style="margin-bottom:14px">
            <div class="zj-card-h">{{ t('orn.byBranch') }}</div>
            <table class="zj-table"><tbody>
                <tr v-for="s in stocks" :key="s.branch_id"><td>{{ s.branch }}</td><td class="r zj-num">{{ t('orn.pieces', { n: count(s.quantity) }) }}</td><td v-if="s.value !== null" class="r zj-num">{{ money(s.value) }}</td></tr>
            </tbody></table>
        </div>

        <div class="zj-card">
            <div class="zj-card-h">{{ t('orn.history') }}</div>
            <div v-if="!movements.data.length" class="zj-empty">{{ t('orn.noHistory') }}</div>
            <div class="zj-tablewrap" v-else>
                <table class="zj-table">
                    <thead><tr><th>{{ t('orn.when') }}</th><th>{{ t('orn.change') }}</th><th class="r">{{ t('orn.qty') }}</th><th class="r">{{ t('orn.after') }}</th><th>{{ t('orn.by') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="m in movements.data" :key="m.id">
                            <td class="zj-num">{{ m.at }}<div class="zj-hint">{{ m.branch }}</div></td>
                            <td>
                                {{ t(`orn.move.${m.type}`) }}<span v-if="m.counterpart"> · {{ m.counterpart }}</span>
                                <div v-if="m.reason" class="zj-hint">{{ m.reason }}</div>
                                <Link v-if="m.invoice_id" :href="route('app.invoices.show', m.invoice_id)" class="zj-hint">{{ t('orn.invoice') }} #{{ m.invoice_id }}</Link>
                            </td>
                            <td class="r zj-num">{{ signed(m.qty_delta) }}<div v-if="m.value_delta !== null" class="zj-hint">{{ money(m.value_delta) }}</div></td>
                            <td class="r zj-num">{{ count(m.qty_after) }}</td>
                            <td>{{ m.by || '' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
        <Pagination :links="movements.links" />

        <Sheet :model-value="sheet === 'receive'" :title="t('orn.receive')" @update:model-value="close"><OrnamentReceiveForm v-if="sheet === 'receive'" :product="product" :suppliers="suppliers" @done="close" /></Sheet>
        <Sheet :model-value="sheet === 'adjust'" :title="t('orn.adjust')" @update:model-value="close"><OrnamentAdjustForm v-if="sheet === 'adjust'" :product="product" @done="close" /></Sheet>
        <Sheet :model-value="sheet === 'transfer'" :title="t('orn.transfer')" @update:model-value="close"><OrnamentTransferForm v-if="sheet === 'transfer'" :product="product" :branches="branches" @done="close" /></Sheet>
        <Sheet :model-value="sheet === 'edit'" :title="t('orn.edit')" @update:model-value="close"><OrnamentProductForm v-if="sheet === 'edit'" :product="product" :categories="categories" :can-see-cost="can.seeCost" @done="close" /></Sheet>
    </AppLayout>
</template>
