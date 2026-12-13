<script setup>
import { Link } from '@inertiajs/vue3';
import ReportShell from '@/Components/reports/ReportShell.vue';
import { useI18n } from '@/composables/useI18n';
import { formatGrams, formatMoney, formatPlain } from '@/support/format';

/** Stock in hand now, its age, what was sold in the period, and the reconciliation to the ledger (difference shown). */
defineProps({ report: Object, filters: Object, branches: { type: Array, default: () => [] }, can: { type: Object, default: () => ({}) } });
const { t, lang } = useI18n();
const grams = (v) => formatGrams(v, { lang: lang.value });
const plain = (v) => formatPlain(v, { lang: lang.value });
const money = (v) => formatMoney(v, { lang: lang.value });
</script>

<template>
    <ReportShell name="stock" :filters="filters" :branches="branches" :can="can">
        <div class="zj-grid cols-4">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.inHand') }} ({{ plain(report.as_of) }})</div><div class="zj-stat-v zj-num">{{ plain(report.totals.count) }}</div><div class="zj-stat-s">{{ t('reports.pieces') }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.fine') }}</div><div class="zj-stat-v zj-num">{{ grams(report.totals.fine_weight) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.net') }}</div><div class="zj-stat-v zj-num">{{ grams(report.totals.net_weight) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.sold') }}</div><div class="zj-stat-v zj-num">{{ plain(report.sold.count) }}</div><div class="zj-stat-s">{{ grams(report.sold.fine_weight) }}</div></div>
        </div>

        <section class="zj-card rp-sec" :class="{ 'rp-warn': !report.reconciliation.matches }">
            <h2>{{ t('reports.recon', { account: `${report.reconciliation.account_code} ${report.reconciliation.account_name}` }) }}</h2>
            <p class="zj-muted rp-pad">{{ t('reports.reconHint') }} <strong>{{ report.reconciliation.matches ? t('reports.reconOk') : t('reports.reconDiff') }}</strong></p>
            <div class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.purity') }}</th><th class="r">{{ t('reports.stockFine') }}</th><th class="r">{{ t('reports.ledgerFine') }}</th><th class="r">{{ t('reports.difference') }}</th></tr></thead>
                <tbody>
                    <tr v-for="r in report.reconciliation.by_purity" :key="r.purity"><td>{{ r.purity }}</td><td class="r zj-num">{{ grams(r.stock_fine) }}</td><td class="r zj-num">{{ grams(r.ledger_fine) }}</td><td class="r zj-num">{{ grams(r.difference) }}</td></tr>
                    <tr class="rp-total"><td>{{ t('reports.total') }}</td><td class="r zj-num">{{ grams(report.reconciliation.stock_fine) }}</td><td class="r zj-num">{{ grams(report.reconciliation.ledger_fine) }}</td><td class="r zj-num">{{ grams(report.reconciliation.difference) }}</td></tr>
                </tbody>
            </table></div>
        </section>

        <div class="zj-grid cols-2">
            <section v-for="sec in [['reports.byBranch', report.by_branch, 'branch'], ['reports.byPurity', report.by_purity, 'purity']]" :key="sec[0]" class="zj-card rp-sec">
                <h2>{{ t(sec[0]) }}</h2>
                <p v-if="!sec[1].length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t(sec[2] === 'branch' ? 'reports.branch' : 'reports.purity') }}</th><th class="r">{{ t('reports.pieces') }}</th><th class="r">{{ t('reports.net') }}</th><th class="r">{{ t('reports.fine') }}</th></tr></thead>
                    <tbody><tr v-for="r in sec[1]" :key="r[sec[2]]"><td>{{ r[sec[2]] }}</td><td class="r zj-num">{{ plain(r.count) }}</td><td class="r zj-num">{{ grams(r.net_weight) }}</td><td class="r zj-num">{{ grams(r.fine_weight) }}</td></tr></tbody>
                </table></div>
            </section>
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.byCategory') }}</h2>
                <p v-if="!report.by_category.length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('reports.category') }}</th><th class="r">{{ t('reports.pieces') }}</th><th class="r">{{ t('reports.net') }}</th><th class="r">{{ t('reports.fine') }}</th></tr></thead>
                    <tbody><tr v-for="r in report.by_category" :key="r.category_id"><td>{{ lang === 'en' ? r.name_en : r.name_bn }}</td><td class="r zj-num">{{ plain(r.count) }}</td><td class="r zj-num">{{ grams(r.net_weight) }}</td><td class="r zj-num">{{ grams(r.fine_weight) }}</td></tr></tbody>
                </table></div>
            </section>
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.ageing') }}</h2>
                <div class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('reports.days') }}</th><th class="r">{{ t('reports.pieces') }}</th><th class="r">{{ t('reports.net') }}</th><th class="r">{{ t('reports.fine') }}</th></tr></thead>
                    <tbody><tr v-for="r in report.ageing" :key="r.bucket"><td>{{ t(`reports.bucket.${r.bucket}`) }}</td><td class="r zj-num">{{ plain(r.count) }}</td><td class="r zj-num">{{ grams(r.net_weight) }}</td><td class="r zj-num">{{ grams(r.fine_weight) }}</td></tr></tbody>
                </table></div>
            </section>
        </div>

        <section class="zj-card rp-sec">
            <h2>{{ t('reports.sold') }}</h2>
            <p v-if="!report.sold_by_purity.length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.purity') }}</th><th class="r">{{ t('reports.pieces') }}</th><th class="r">{{ t('reports.net') }}</th><th class="r">{{ t('reports.fine') }}</th></tr></thead>
                <tbody><tr v-for="r in report.sold_by_purity" :key="r.purity"><td>{{ r.purity }}</td><td class="r zj-num">{{ plain(r.count) }}</td><td class="r zj-num">{{ grams(r.net_weight) }}</td><td class="r zj-num">{{ grams(r.fine_weight) }}</td></tr></tbody>
            </table></div>
        </section>

        <section class="zj-card rp-sec">
            <h2>{{ t('reports.oldest') }}</h2>
            <p v-if="!report.oldest.length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.tag') }}</th><th>{{ t('reports.branch') }}</th><th>{{ t('reports.received') }}</th><th class="r">{{ t('reports.days') }}</th><th class="r">{{ t('reports.fine') }}</th></tr></thead>
                <tbody><tr v-for="r in report.oldest" :key="r.id"><td><Link :href="route('app.items.show', r.id)" class="zj-num">{{ r.tag_no }}</Link></td><td>{{ r.branch }}</td><td>{{ plain(r.received) }}</td><td class="r zj-num">{{ plain(r.days) }}</td><td class="r zj-num">{{ grams(r.fine_weight) }}</td></tr></tbody>
            </table></div>
        </section>

        <section v-if="report.ornaments" class="zj-card rp-sec" :class="{ 'rp-warn': report.ornaments.reconciliation && !report.ornaments.reconciliation.matches }">
            <h2>{{ t('orn.report.stock') }}</h2>
            <div class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('orn.category') }}</th><th class="r">{{ t('orn.totals.products') }}</th><th class="r">{{ t('orn.totals.pieces') }}</th><th class="r">{{ t('orn.totals.valueCost') }}</th><th class="r">{{ t('orn.totals.valueSale') }}</th></tr></thead>
                <tbody>
                    <tr v-for="r in report.ornaments.by_category" :key="r.category"><td>{{ r.category || '—' }}</td><td class="r zj-num">{{ plain(r.products) }}</td><td class="r zj-num">{{ plain(r.pieces) }}</td><td class="r zj-num">{{ money(r.value_cost) }}</td><td class="r zj-num">{{ money(r.value_sale) }}</td></tr>
                    <tr class="rp-total"><td>{{ t('reports.total') }}</td><td class="r zj-num">{{ plain(report.ornaments.totals.products) }}</td><td class="r zj-num">{{ plain(report.ornaments.totals.pieces) }}</td><td class="r zj-num">{{ money(report.ornaments.totals.value_cost) }}</td><td class="r zj-num">{{ money(report.ornaments.totals.value_sale) }}</td></tr>
                </tbody>
            </table></div>
            <p v-if="report.ornaments.totals.low > 0" class="zj-muted rp-pad">{{ t('orn.totals.low') }}: {{ plain(report.ornaments.totals.low) }}</p>
            <p v-if="report.ornaments.reconciliation" class="zj-muted rp-pad">
                {{ t('orn.report.reconcile', { code: report.ornaments.reconciliation.account_code }) }}:
                {{ t('orn.report.ledger') }} <span class="zj-num">{{ money(report.ornaments.reconciliation.ledger_value) }}</span> ·
                {{ t('orn.report.difference') }} <strong class="zj-num">{{ money(report.ornaments.reconciliation.difference) }}</strong>
            </p>
        </section>
    </ReportShell>
</template>

<style scoped>
.rp-sec { margin-top: 16px; }
.rp-sec h2 { font-size: 15px; margin: 12px 16px 8px; }
.rp-pad { margin: 0 16px 8px; }
.rp-warn { border-left: 4px solid var(--zj-warn, #b45309); }
.rp-total td { font-weight: 600; }
</style>
