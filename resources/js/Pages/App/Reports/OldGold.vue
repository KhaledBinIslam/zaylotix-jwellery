<script setup>
import { Link } from '@inertiajs/vue3';
import ReportShell from '@/Components/reports/ReportShell.vue';
import { useI18n } from '@/composables/useI18n';
import { formatGrams, formatMoney, formatPlain } from '@/support/format';

/** Old gold bought and exchanged in the period; cancelled transactions listed apart. */
defineProps({ report: Object, filters: Object, branches: { type: Array, default: () => [] }, can: { type: Object, default: () => ({}) } });
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { lang: lang.value });
const grams = (v) => formatGrams(v, { lang: lang.value });
const plain = (v) => formatPlain(v, { lang: lang.value });
</script>

<template>
    <ReportShell name="oldGold" :filters="filters" :branches="branches" :can="can">
        <div class="zj-grid cols-4">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.transactions') }}</div><div class="zj-stat-v zj-num">{{ plain(report.totals.count) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.value') }}</div><div class="zj-stat-v zj-num">{{ money(report.totals.total_value) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.deduction') }}</div><div class="zj-stat-v zj-num">{{ money(report.totals.deduction_total) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.paid') }}</div><div class="zj-stat-v zj-num">{{ money(report.totals.paid_total) }}</div></div>
        </div>
        <div class="zj-grid cols-2">
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.type') }}</h2>
                <p v-if="!report.by_type.length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('reports.type') }}</th><th class="r">{{ t('reports.count') }}</th><th class="r">{{ t('reports.grossValue') }}</th><th class="r">{{ t('reports.value') }}</th></tr></thead>
                    <tbody><tr v-for="r in report.by_type" :key="r.type"><td>{{ t(`reports.type.${r.type}`) }}</td><td class="r zj-num">{{ plain(r.count) }}</td><td class="r zj-num">{{ money(r.gross_value) }}</td><td class="r zj-num">{{ money(r.total_value) }}</td></tr></tbody>
                </table></div>
            </section>
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.byPurity') }}</h2>
                <p v-if="!report.by_purity.length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('reports.purity') }}</th><th class="r">{{ t('reports.lines') }}</th><th class="r">{{ t('reports.net') }}</th><th class="r">{{ t('reports.fine') }}</th><th class="r">{{ t('reports.value') }}</th></tr></thead>
                    <tbody><tr v-for="r in report.by_purity" :key="r.purity"><td>{{ r.purity }}</td><td class="r zj-num">{{ plain(r.lines) }}</td><td class="r zj-num">{{ grams(r.net_weight) }}</td><td class="r zj-num">{{ grams(r.fine_weight) }}</td><td class="r zj-num">{{ money(r.value) }}</td></tr></tbody>
                </table></div>
            </section>
        </div>
        <section v-for="[key, title] in [['transactions', 'reports.transactions'], ['cancelled', 'reports.cancelledTx']]" :key="key" class="zj-card rp-sec">
            <h2>{{ t(title) }}</h2>
            <p v-if="!report[key].length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.oldGold') }}</th><th>{{ t('reports.date') }}</th><th>{{ t('reports.type') }}</th><th>{{ t('reports.customer') }}</th><th>{{ t('reports.invoice') }}</th><th class="r">{{ t('reports.value') }}</th><th>{{ t('reports.journal') }}</th></tr></thead>
                <tbody><tr v-for="r in report[key]" :key="r.id">
                    <td><Link :href="route('app.oldGold.show', r.id)" class="zj-num">{{ r.number }}</Link></td><td>{{ plain(r.date) }}</td><td>{{ t(`reports.type.${r.type}`) }}</td><td>{{ r.party || '—' }}</td>
                    <td><Link v-if="r.invoice_id" :href="route('app.invoices.show', r.invoice_id)" class="zj-num">{{ r.invoice_number }}</Link><span v-else>—</span></td>
                    <td class="r zj-num">{{ money(r.total_value) }}</td>
                    <td><Link v-if="r.journal_id" :href="route('app.accounts.show', r.journal_id)" class="zj-num">#{{ plain(r.journal_id) }}</Link><span v-else>—</span></td>
                </tr></tbody>
            </table></div>
        </section>
    </ReportShell>
</template>

<style scoped>
.rp-sec { margin-top: 16px; }
.rp-sec h2 { font-size: 15px; margin: 12px 16px 8px; }
</style>
