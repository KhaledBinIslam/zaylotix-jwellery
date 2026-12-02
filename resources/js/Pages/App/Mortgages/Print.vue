<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { translations } from '@/i18n';
import { formatGrams, formatMoney, formatPlain } from '@/support/format';

/**
 * Printable mortgage receipt / agreement from the STORED snapshot only. The agreement wording is the shop's own text,
 * snapshotted when the mortgage was opened (setting mortgage.agreement_text / mortgage.receipt_text); this page adds no
 * legal clause of its own. Language = the shop's language.
 */
const props = defineProps({ mortgage: Object, doc: String, printLang: String, shopInfo: Object });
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
const wording = computed(() => (props.doc === 'agreement' ? props.mortgage.agreement_text : props.mortgage.receipt_text));
const p = computed(() => props.mortgage.policy);
function printNow() { if (typeof window !== 'undefined') window.print(); }
</script>

<template>
    <Head :title="mortgage.number" />
    <div class="mg-print">
        <div class="no-print mg-bar">
            <Link :href="route('app.mortgages.show', mortgage.id)">{{ t('print.back') }}</Link>
            <a :href="route('app.mortgages.print', { mortgage: mortgage.id, doc: 'receipt' })">{{ t('mortgage.printTitle.receipt') }}</a>
            <a :href="route('app.mortgages.print', { mortgage: mortgage.id, doc: 'agreement' })">{{ t('mortgage.printTitle.agreement') }}</a>
            <button type="button" @click="printNow">{{ t('print.now') }}</button>
        </div>

        <header class="mg-head">
            <h1>{{ shopName }}</h1>
            <p v-if="shopInfo.address">{{ shopInfo.address }}</p>
            <p v-if="shopInfo.phone" class="num">{{ shopInfo.phone }}</p>
            <h2>{{ t(`mortgage.printTitle.${doc}`) }}</h2>
        </header>

        <table class="mg-meta">
            <tr><th>{{ t('mortgage.number') }}</th><td class="num">{{ mortgage.number }}</td><th>{{ t('mortgage.start') }}</th><td class="num">{{ plain(mortgage.start_date) }}</td></tr>
            <tr><th>{{ t('mortgage.customer') }}</th><td>{{ mortgage.party ? mortgage.party.name : '' }} <span v-if="mortgage.party" class="num">{{ mortgage.party.phone }}</span></td><th>{{ t('mortgage.maturity') }}</th><td class="num">{{ plain(mortgage.maturity_date) }}</td></tr>
            <tr><th>{{ t('mortgage.principal') }}</th><td class="num">{{ money(mortgage.principal) }}</td><th>{{ t('mortgage.method') }}</th>
                <td>{{ t(`mortgage.method.${p.method}`) }} · <span class="num">{{ p.method === 'fixed_per_month' ? money(p.fixed_monthly_amount) : plain(p.monthly_rate_percent) + '%' }}</span> · {{ t(`mortgage.dayCount.${p.day_count}`) }}</td></tr>
        </table>

        <table class="mg-items">
            <thead><tr><th>{{ t('mortgage.description') }}</th><th>{{ t('mortgage.purity') }}</th><th>{{ t('mortgage.gross') }}</th><th>{{ t('mortgage.net') }}</th><th>{{ t('mortgage.fine') }}</th></tr></thead>
            <tbody><tr v-for="it in mortgage.items" :key="it.id">
                <td>{{ it.description }}</td><td>{{ it.purity_code }}</td><td class="num">{{ grams(it.gross) }}</td><td class="num">{{ grams(it.net) }}</td><td class="num">{{ grams(it.fine) }}</td>
            </tr></tbody>
        </table>

        <section class="mg-wording">
            <p v-if="wording" style="white-space: pre-line">{{ wording }}</p>
            <p v-else-if="doc === 'agreement'" class="no-print mg-note">{{ t('mortgage.noAgreementText') }}</p>
        </section>

        <footer class="mg-sign">
            <div>{{ t('mortgage.signCustomer') }}</div>
            <div>{{ t('mortgage.signShop') }}</div>
        </footer>
    </div>
</template>

<style scoped>
.mg-print { max-width: 190mm; margin: 0 auto; padding: 16px; background: #fff; color: #000; font-size: 13px; }
.mg-bar { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
.mg-head { text-align: center; }
.mg-head h1 { margin: 0; font-size: 20px; }
.mg-head h2 { font-size: 16px; margin: 8px 0 12px; }
.mg-meta, .mg-items { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
.mg-meta th, .mg-meta td, .mg-items th, .mg-items td { border: 1px solid #999; padding: 4px 6px; text-align: left; }
.num { font-variant-numeric: tabular-nums; }
.mg-sign { display: flex; justify-content: space-between; margin-top: 48px; }
.mg-sign div { border-top: 1px solid #000; padding-top: 4px; min-width: 40%; text-align: center; }
.mg-note { color: #a00; }
@media print { .no-print { display: none; } .mg-print { padding: 0; } }
</style>
