<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { translations } from '@/i18n';
import { formatGrams, formatMoney, formatPlain } from '@/support/format';

/** Printable work order / karigar statement from the stored rows only. Language = the shop's language. */
const props = defineProps({ order: Object, position: Object, printLang: String, shopInfo: Object });
const L = computed(() => (props.printLang === 'en' ? 'en' : 'bn'));
function t(key, vars) {
    const e = translations[key];
    let s = e ? (e[L.value] ?? e.bn) : key;
    for (const [k, v] of Object.entries(vars || {})) s = s.replaceAll(`{${k}}`, v);
    return s;
}
const money = (v) => (v === null || v === undefined ? '—' : formatMoney(v, { scale: 2, lang: L.value }));
const plain = (v) => formatPlain(v ?? '', { lang: L.value });
const grams = (w) => formatGrams(w.grams, { lang: L.value });
const shopName = computed(() => (L.value === 'en' && props.shopInfo.name_en ? props.shopInfo.name_en : props.shopInfo.name));
function printNow() { if (typeof window !== 'undefined') window.print(); }
</script>

<template>
    <Head :title="order.number" />
    <div class="wo-print">
        <div class="no-print wo-bar">
            <Link :href="route('app.workOrders.show', order.id)">{{ t('wo.printBack') }}</Link>
            <button type="button" @click="printNow">{{ t('wo.printNow') }}</button>
        </div>

        <header class="wo-head">
            <h1>{{ shopName }}</h1>
            <p v-if="shopInfo.address">{{ shopInfo.address }}</p>
            <p v-if="shopInfo.phone" class="num">{{ shopInfo.phone }}</p>
            <h2>{{ t('wo.printTitle') }}</h2>
        </header>

        <table class="wo-facts">
            <tr><th>{{ t('wo.number') }}</th><td class="num">{{ order.number }}</td><th>{{ t('wo.status') }}</th><td>{{ t(`wo.status.${order.status}`) }}</td></tr>
            <tr><th>{{ t('wo.karigar') }}</th><td>{{ order.party ? order.party.name : '' }}<span v-if="order.party && order.party.phone" class="num"> · {{ order.party.phone }}</span></td>
                <th>{{ t('wo.orderDate') }}</th><td class="num">{{ plain(order.order_date) }}</td></tr>
            <tr><th>{{ t('wo.description') }}</th><td colspan="3">{{ order.description }}<span v-if="order.design"> · {{ order.design }}</span></td></tr>
            <tr><th>{{ t('wo.wage') }}</th><td>{{ t(`wo.wageType.${order.wage_type}`) }} · {{ money(order.wage_value) }}</td>
                <th>{{ t('wo.allowedWastage') }}</th><td class="num">{{ plain(order.allowed_wastage_percent) }}%</td></tr>
        </table>

        <h3>{{ t('wo.issues') }}</h3>
        <table class="wo-lines">
            <thead><tr><th>{{ t('wo.date') }}</th><th>{{ t('karigar.purity') }}</th><th class="r">{{ t('karigar.weight') }}</th><th class="r">{{ t('karigar.fine') }}</th></tr></thead>
            <tbody>
                <tr v-for="i in order.issues" :key="i.id"><td class="num">{{ plain(i.date) }}</td><td>{{ i.purity }}</td><td class="r num">{{ grams(i.weight) }}</td><td class="r num">{{ grams(i.fine) }}</td></tr>
                <tr v-if="!order.issues.length"><td colspan="4">{{ t('wo.none') }}</td></tr>
            </tbody>
        </table>

        <h3>{{ t('wo.receipts') }}</h3>
        <table class="wo-lines">
            <thead><tr><th>{{ t('wo.date') }}</th><th>{{ t('wo.kind') }}</th><th>{{ t('karigar.purity') }}</th><th class="r">{{ t('karigar.weight') }}</th><th class="r">{{ t('karigar.fine') }}</th></tr></thead>
            <tbody>
                <tr v-for="r in order.receipts" :key="r.id"><td class="num">{{ plain(r.date) }}</td><td>{{ t(`wo.kind.${r.kind}`) }}<span v-if="r.item_tag" class="num"> · {{ r.item_tag }}</span></td><td>{{ r.purity }}</td><td class="r num">{{ grams(r.weight) }}</td><td class="r num">{{ grams(r.fine) }}</td></tr>
                <tr v-if="!order.receipts.length"><td colspan="5">{{ t('wo.none') }}</td></tr>
            </tbody>
        </table>

        <table class="wo-sum">
            <tr><th>{{ t('wo.issued') }} ({{ t('karigar.fine') }})</th><td class="r num">{{ grams(position.issued_fine) }}</td></tr>
            <tr><th>{{ t('wo.received') }} ({{ t('karigar.fine') }})</th><td class="r num">{{ grams(position.received_fine) }}</td></tr>
            <tr><th>{{ position.wastage_final ? t('wo.wastageFinal') : t('wo.remaining') }}</th><td class="r num">{{ grams(position.wastage_final ? position.wastage_fine : position.remaining_fine) }}
                <span v-if="position.wastage_percent !== null"> · {{ t('wo.wastageVsLimit', { percent: plain(position.wastage_percent), allowed: plain(position.allowed_percent) }) }}</span></td></tr>
            <tr><th>{{ t('wo.wageAccrued') }}</th><td class="r num">{{ money(position.wage_accrued) }}</td></tr>
            <tr><th>{{ t('wo.wagePaid') }}</th><td class="r num">{{ money(position.wage_paid) }}</td></tr>
            <tr><th>{{ t('wo.wageDue') }}</th><td class="r num"><b>{{ money(position.wage_due) }}</b></td></tr>
        </table>

        <div class="wo-sign"><div>{{ t('wo.signKarigar') }}</div><div>{{ t('wo.signShop') }}</div></div>
    </div>
</template>

<style scoped>
.wo-print { max-width: 800px; margin: 0 auto; padding: 16px; background: #fff; color: #111; font-size: 14px; }
.wo-bar { display: flex; gap: 12px; margin-bottom: 16px; }
.wo-head { text-align: center; margin-bottom: 12px; }
.wo-head h1 { margin: 0; font-size: 22px; }
.wo-head h2 { margin: 8px 0 0; font-size: 16px; }
.wo-head p { margin: 2px 0; }
table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
th, td { border: 1px solid #999; padding: 4px 6px; text-align: left; vertical-align: top; }
.r { text-align: right; }
.wo-sum { width: 60%; margin-left: auto; }
.wo-sign { display: flex; justify-content: space-between; margin-top: 48px; }
.wo-sign > div { border-top: 1px solid #111; padding-top: 4px; min-width: 200px; text-align: center; }
@media print { .no-print { display: none; } .wo-print { padding: 0; } }
</style>
