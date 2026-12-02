<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { translations } from '@/i18n';
import { formatGrams, formatMoney, formatPlain } from '@/support/format';

/** Printable custom order receipt from the stored rows only. Language = the shop's language. */
const props = defineProps({ order: Object, advance: Object, printLang: String, shopInfo: Object });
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
    <div class="co-print">
        <div class="no-print co-bar">
            <Link :href="route('app.orders.show', order.id)">{{ t('co.printBack') }}</Link>
            <button type="button" @click="printNow">{{ t('co.printNow') }}</button>
        </div>

        <header class="co-head">
            <h1>{{ shopName }}</h1>
            <p v-if="shopInfo.address">{{ shopInfo.address }}</p>
            <p v-if="shopInfo.phone" class="num">{{ shopInfo.phone }}</p>
            <h2>{{ t('co.printTitle') }}</h2>
        </header>

        <table class="co-facts">
            <tr><th>{{ t('co.number') }}</th><td class="num">{{ order.number }}</td><th>{{ t('co.status') }}</th><td>{{ t(`co.status.${order.status}`) }}</td></tr>
            <tr><th>{{ t('co.customer') }}</th><td>{{ order.party ? order.party.name : '' }}<span v-if="order.party && order.party.phone" class="num"> · {{ order.party.phone }}</span></td>
                <th>{{ t('co.orderDate') }}</th><td class="num">{{ plain(order.order_date) }}</td></tr>
            <tr><th>{{ t('co.description') }}</th><td colspan="3">{{ order.description }}<span v-if="order.design_notes"> · {{ order.design_notes }}</span></td></tr>
            <tr><th>{{ t('co.purity') }}</th><td>{{ order.purity || '—' }}</td>
                <th>{{ t('co.promisedDate') }}</th><td class="num">{{ order.promised_date ? plain(order.promised_date) : '—' }}</td></tr>
            <tr v-if="order.weight_min || order.weight_max"><th>{{ t('co.weightRange') }}</th>
                <td colspan="3" class="num">{{ order.weight_min ? grams(order.weight_min) : '' }}<span v-if="order.weight_min && order.weight_max"> – </span>{{ order.weight_max ? grams(order.weight_max) : '' }}</td></tr>
            <tr v-if="order.estimate_min || order.estimate_max"><th>{{ t('co.estimate') }}</th>
                <td colspan="3" class="num">{{ order.estimate_min ? money(order.estimate_min) : '' }}<span v-if="order.estimate_min && order.estimate_max"> – </span>{{ order.estimate_max ? money(order.estimate_max) : '' }} ({{ t('co.estimateAt', { rate: money(order.rate_per_bhori) }) }})</td></tr>
        </table>

        <h3>{{ t('co.payments') }}</h3>
        <table class="co-lines">
            <thead><tr><th>{{ t('co.date') }}</th><th>{{ t('co.status') }}</th><th>{{ t('co.method') }}</th><th class="r">{{ t('co.amount') }}</th></tr></thead>
            <tbody>
                <tr v-for="p in order.payments" :key="p.id"><td class="num">{{ plain(p.date) }}</td><td>{{ t(`co.kind.${p.kind}`) }}</td><td>{{ t(`co.method.${p.method}`) }}</td><td class="r num">{{ money(p.amount) }}</td></tr>
                <tr v-if="!order.payments.length"><td colspan="4">{{ t('co.none') }}</td></tr>
            </tbody>
        </table>

        <table class="co-sum">
            <tr><th>{{ t('co.advanceReceived') }}</th><td class="r num">{{ money(advance.received) }}</td></tr>
            <tr v-if="advance.refunded !== '0.00'"><th>{{ t('co.advanceRefunded') }}</th><td class="r num">{{ money(advance.refunded) }}</td></tr>
            <tr v-if="order.status === 'delivered'"><th>{{ t('co.advanceApplied') }}</th><td class="r num">{{ money(advance.applied) }}</td></tr>
            <tr><th>{{ t('co.advanceOutstanding') }}</th><td class="r num"><b>{{ money(advance.outstanding) }}</b></td></tr>
        </table>
        <p class="co-note">{{ t('co.printNote') }}</p>

        <div class="co-sign"><div>{{ t('co.signCustomer') }}</div><div>{{ t('co.signShop') }}</div></div>
    </div>
</template>

<style scoped>
.co-print { max-width: 800px; margin: 0 auto; padding: 16px; background: #fff; color: #111; font-size: 14px; }
.co-bar { display: flex; gap: 12px; margin-bottom: 16px; }
.co-head { text-align: center; margin-bottom: 12px; }
.co-head h1 { margin: 0; font-size: 22px; }
.co-head h2 { margin: 8px 0 0; font-size: 16px; }
.co-head p { margin: 2px 0; }
table { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
th, td { border: 1px solid #999; padding: 4px 6px; text-align: left; vertical-align: top; }
.r { text-align: right; }
.co-sum { width: 60%; margin-left: auto; }
.co-note { font-size: 12px; }
.co-sign { display: flex; justify-content: space-between; margin-top: 48px; }
.co-sign > div { border-top: 1px solid #111; padding-top: 4px; min-width: 200px; text-align: center; }
@media print { .no-print { display: none; } .co-print { padding: 0; } }
</style>
