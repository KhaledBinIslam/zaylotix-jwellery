<script setup>
import { Link } from '@inertiajs/vue3';
import ReportShell from '@/Components/reports/ReportShell.vue';
import { useI18n } from '@/composables/useI18n';
import { formatGrams, formatMoney, formatPlain } from '@/support/format';

/** Sales of the period. Posted invoices only; cancelled ones listed apart. Every figure is the server's exact string. */
defineProps({ report: Object, filters: Object, branches: { type: Array, default: () => [] }, can: { type: Object, default: () => ({}) } });
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { lang: lang.value });
const grams = (v) => formatGrams(v, { lang: lang.value });
const plain = (v) => formatPlain(v, { lang: lang.value });
</script>

<template>
    <ReportShell name="sales" :filters="filters" :branches="branches" :can="can">
        <div class="zj-grid cols-4">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.grandTotal') }}</div><div class="zj-stat-v zj-num">{{ money(report.totals.grand_total) }}</div><div class="zj-stat-s">{{ t('reports.invoices') }}: {{ plain(report.totals.count) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.vat') }}</div><div class="zj-stat-v zj-num">{{ money(report.totals.tax_total) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.discount') }}</div><div class="zj-stat-v zj-num">{{ money(report.totals.discount_total) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.due') }}</div><div class="zj-stat-v zj-num">{{ money(report.totals.due_total) }}</div><div class="zj-stat-s">{{ t('reports.paid') }}: {{ money(report.totals.paid_total) }}</div></div>
        </div>

        <section class="zj-card rp-sec">
            <h2>{{ t('reports.byDay') }}</h2>
            <p v-if="!report.by_day.length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.date') }}</th><th class="r">{{ t('reports.invoices') }}</th><th class="r">{{ t('reports.subtotal') }}</th><th class="r">{{ t('reports.discount') }}</th><th class="r">{{ t('reports.vat') }}</th><th class="r">{{ t('reports.roundOff') }}</th><th class="r">{{ t('reports.grandTotal') }}</th></tr></thead>
                <tbody><tr v-for="r in report.by_day" :key="r.date"><td>{{ plain(r.date) }}</td><td class="r zj-num">{{ plain(r.count) }}</td><td class="r zj-num">{{ money(r.subtotal) }}</td><td class="r zj-num">{{ money(r.discount_total) }}</td><td class="r zj-num">{{ money(r.tax_total) }}</td><td class="r zj-num">{{ money(r.round_off) }}</td><td class="r zj-num">{{ money(r.grand_total) }}</td></tr></tbody>
            </table></div>
        </section>

        <div class="zj-grid cols-2">
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.byCategory') }}</h2>
                <p v-if="!report.by_category.length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('reports.category') }}</th><th class="r">{{ t('reports.lines') }}</th><th class="r">{{ t('reports.fine') }}</th><th class="r">{{ t('reports.lineTotal') }}</th></tr></thead>
                    <tbody><tr v-for="r in report.by_category" :key="r.category"><td>{{ r.category || '—' }}</td><td class="r zj-num">{{ plain(r.lines) }}</td><td class="r zj-num">{{ grams(r.fine_weight) }}</td><td class="r zj-num">{{ money(r.line_total) }}</td></tr></tbody>
                </table></div>
            </section>
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.byPurity') }}</h2>
                <p v-if="!report.by_purity.length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('reports.purity') }}</th><th class="r">{{ t('reports.lines') }}</th><th class="r">{{ t('reports.net') }}</th><th class="r">{{ t('reports.fine') }}</th><th class="r">{{ t('reports.vat') }}</th><th class="r">{{ t('reports.lineTotal') }}</th></tr></thead>
                    <tbody><tr v-for="r in report.by_purity" :key="r.purity"><td>{{ r.purity }}</td><td class="r zj-num">{{ plain(r.lines) }}</td><td class="r zj-num">{{ grams(r.net_weight) }}</td><td class="r zj-num">{{ grams(r.fine_weight) }}</td><td class="r zj-num">{{ money(r.tax) }}</td><td class="r zj-num">{{ money(r.line_total) }}</td></tr></tbody>
                </table></div>
            </section>
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.bySalesperson') }}</h2>
                <p v-if="!report.by_salesperson.length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('reports.salesperson') }}</th><th class="r">{{ t('reports.invoices') }}</th><th class="r">{{ t('reports.grandTotal') }}</th></tr></thead>
                    <tbody><tr v-for="r in report.by_salesperson" :key="r.user_id"><td>{{ r.name }}</td><td class="r zj-num">{{ plain(r.count) }}</td><td class="r zj-num">{{ money(r.grand_total) }}</td></tr></tbody>
                </table></div>
            </section>
            <section class="zj-card rp-sec">
                <h2>{{ t('reports.byBranch') }}</h2>
                <p v-if="!report.by_branch.length" class="zj-empty">{{ t('reports.empty') }}</p>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('reports.branch') }}</th><th class="r">{{ t('reports.invoices') }}</th><th class="r">{{ t('reports.grandTotal') }}</th></tr></thead>
                    <tbody><tr v-for="r in report.by_branch" :key="r.branch_id"><td>{{ r.branch }}</td><td class="r zj-num">{{ plain(r.count) }}</td><td class="r zj-num">{{ money(r.grand_total) }}</td></tr></tbody>
                </table></div>
            </section>
        </div>

        <section v-if="report.ornaments" class="zj-card rp-sec">
            <h2>{{ t('orn.report.sales') }} <span class="zj-muted zj-num">{{ money(report.ornaments.totals.line_total) }}</span></h2>
            <p v-if="!report.ornaments.by_category.length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('orn.category') }}</th><th class="r">{{ t('orn.report.lines') }}</th><th class="r">{{ t('orn.totals.pieces') }}</th><th class="r">{{ t('reports.discount') }}</th><th class="r">{{ t('reports.vat') }}</th><th class="r">{{ t('reports.grandTotal') }}</th></tr></thead>
                <tbody>
                    <tr v-for="r in report.ornaments.by_category" :key="r.category"><td>{{ r.category || '—' }}</td><td class="r zj-num">{{ plain(r.lines) }}</td><td class="r zj-num">{{ plain(r.quantity) }}</td><td class="r zj-num">{{ money(r.line_discount) }}</td><td class="r zj-num">{{ money(r.tax) }}</td><td class="r zj-num">{{ money(r.line_total) }}</td></tr>
                    <tr class="rp-total"><td>{{ t('reports.total') }}</td><td class="r zj-num">{{ plain(report.ornaments.totals.lines) }}</td><td class="r zj-num">{{ plain(report.ornaments.totals.quantity) }}</td><td class="r zj-num">{{ money(report.ornaments.totals.line_discount) }}</td><td class="r zj-num">{{ money(report.ornaments.totals.tax) }}</td><td class="r zj-num">{{ money(report.ornaments.totals.line_total) }}</td></tr>
                </tbody>
            </table></div>
        </section>

        <section class="zj-card rp-sec">
            <h2>{{ t('reports.invoices') }}</h2>
            <p v-if="!report.invoices.length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.invoice') }}</th><th>{{ t('reports.date') }}</th><th>{{ t('reports.customer') }}</th><th>{{ t('reports.salesperson') }}</th><th class="r">{{ t('reports.grandTotal') }}</th><th class="r">{{ t('reports.due') }}</th><th>{{ t('reports.journal') }}</th></tr></thead>
                <tbody><tr v-for="r in report.invoices" :key="r.id">
                    <td><Link :href="route('app.invoices.show', r.id)" class="zj-num">{{ r.number }}</Link></td><td>{{ plain(r.date) }}</td><td>{{ r.party || '—' }}</td><td>{{ r.seller || '—' }}</td>
                    <td class="r zj-num">{{ money(r.grand_total) }}</td><td class="r zj-num">{{ money(r.due_total) }}</td>
                    <td><Link v-if="r.journal_id" :href="route('app.accounts.show', r.journal_id)" class="zj-num">#{{ plain(r.journal_id) }}</Link><span v-else>—</span></td>
                </tr></tbody>
            </table></div>
        </section>

        <section class="zj-card rp-sec">
            <h2>{{ t('reports.cancelled') }} <span class="zj-muted zj-num">{{ money(report.cancelled_totals.grand_total) }}</span></h2>
            <p v-if="!report.cancelled.length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.invoice') }}</th><th>{{ t('reports.date') }}</th><th>{{ t('reports.reason') }}</th><th class="r">{{ t('reports.grandTotal') }}</th><th>{{ t('reports.reversal') }}</th></tr></thead>
                <tbody><tr v-for="r in report.cancelled" :key="r.id">
                    <td><Link :href="route('app.invoices.show', r.id)" class="zj-num">{{ r.number }}</Link></td><td>{{ plain(r.date) }}</td><td>{{ r.cancel_reason || '—' }}</td>
                    <td class="r zj-num">{{ money(r.grand_total) }}</td>
                    <td><Link v-if="r.cancel_journal_id" :href="route('app.accounts.show', r.cancel_journal_id)" class="zj-num">#{{ plain(r.cancel_journal_id) }}</Link><span v-else>—</span></td>
                </tr></tbody>
            </table></div>
        </section>
    </ReportShell>
</template>

<style scoped>
.rp-sec { margin-top: 16px; }
.rp-sec h2 { font-size: 15px; margin: 12px 16px 8px; }
.rp-total td { font-weight: 600; }
</style>
