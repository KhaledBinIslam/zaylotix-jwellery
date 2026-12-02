<script setup>
import { Link } from '@inertiajs/vue3';
import ReportShell from '@/Components/reports/ReportShell.vue';
import { useI18n } from '@/composables/useI18n';
import { formatGrams, formatMoney, formatPlain } from '@/support/format';

/** One day: sales, how they were paid, cash/bank movement and closing balances, expenses, old gold. */
defineProps({ report: Object, filters: Object, branches: { type: Array, default: () => [] }, can: { type: Object, default: () => ({}) } });
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { lang: lang.value });
const grams = (v) => formatGrams(v, { lang: lang.value });
const plain = (v) => formatPlain(v, { lang: lang.value });
</script>

<template>
    <ReportShell name="daily" :filters="filters" :branches="branches" :can="can" single>
        <div class="zj-grid cols-4">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.sales') }} ({{ plain(report.date) }})</div><div class="zj-stat-v zj-num">{{ money(report.sales.grand_total) }}</div>
                <div class="zj-stat-s">{{ t('reports.invoices') }}: {{ plain(report.sales.count) }} · {{ t('reports.cancelledCount', { count: plain(report.sales.cancelled_count) }) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.expenses') }}</div><div class="zj-stat-v zj-num">{{ money(report.expense_total) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.oldGold') }}</div><div class="zj-stat-v zj-num">{{ money(report.old_gold.total_value) }}</div><div class="zj-stat-s">{{ grams(report.old_gold.fine_weight) }}</div></div>
            <div class="zj-card zj-stat is-accent"><div class="zj-stat-l">{{ t('reports.closingCash') }}</div><div class="zj-stat-v zj-num">{{ money(report.closing_cash) }}</div></div>
        </div>

        <div class="zj-grid cols-2">
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.receiptsByMethod') }}</h2>
                <p v-if="!report.receipts_by_method.length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('reports.method') }}</th><th class="r">{{ t('reports.count') }}</th><th class="r">{{ t('reports.receipts') }}</th></tr></thead>
                    <tbody><tr v-for="r in report.receipts_by_method" :key="r.method"><td>{{ t(`reports.method.${r.method}`) }}</td><td class="r zj-num">{{ plain(r.count) }}</td><td class="r zj-num">{{ money(r.amount) }}</td></tr></tbody>
                </table></div>
            </section>
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.expenses') }}</h2>
                <p v-if="!report.expenses.length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <tbody><tr v-for="r in report.expenses" :key="r.key"><td>{{ t(`reports.expense.${r.key}`) }}</td><td class="r zj-num">{{ money(r.amount) }}</td></tr></tbody>
                </table></div>
            </section>
        </div>

        <section class="zj-card rp-sec">
            <h2>{{ t('reports.cashBank') }}</h2>
            <div class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.account') }}</th><th class="r">{{ t('reports.opening') }}</th><th class="r">{{ t('reports.receipts') }}</th><th class="r">{{ t('reports.payments') }}</th><th class="r">{{ t('reports.closing') }}</th></tr></thead>
                <tbody><tr v-for="a in report.accounts" :key="a.key"><td>{{ t(`reports.method.${a.key}`) }}</td><td class="r zj-num">{{ money(a.opening) }}</td><td class="r zj-num">{{ money(a.receipts) }}</td><td class="r zj-num">{{ money(a.payments) }}</td><td class="r zj-num">{{ money(a.closing) }}</td></tr></tbody>
            </table></div>
        </section>

        <section class="zj-card rp-sec">
            <h2>{{ t('reports.cashLines') }}</h2>
            <p v-if="!report.journals.length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.journal') }}</th><th>{{ t('reports.memo') }}</th><th>{{ t('reports.account') }}</th><th class="r">{{ t('reports.receipts') }}</th><th class="r">{{ t('reports.payments') }}</th></tr></thead>
                <tbody><tr v-for="(r, i) in report.journals" :key="i">
                    <td><Link :href="route('app.accounts.show', r.journal_id)" class="zj-num">#{{ plain(r.number) }}</Link></td><td>{{ r.memo }}</td><td>{{ t(`reports.method.${r.account}`) }}</td>
                    <td class="r zj-num">{{ r.receipt ? money(r.receipt) : '' }}</td><td class="r zj-num">{{ r.payment ? money(r.payment) : '' }}</td>
                </tr></tbody>
            </table></div>
        </section>
    </ReportShell>
</template>

<style scoped>
.rp-sec { margin-top: 16px; }
.rp-sec h2 { font-size: 15px; margin: 12px 16px 8px; }
</style>
