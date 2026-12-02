<script setup>
import { Link } from '@inertiajs/vue3';
import ReportShell from '@/Components/reports/ReportShell.vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, formatPlain } from '@/support/format';

/** Active mortgage loans as of min(to, today): principal outstanding, interest due, status — from the mortgage library. */
defineProps({ report: Object, filters: Object, branches: { type: Array, default: () => [] }, can: { type: Object, default: () => ({}) } });
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { lang: lang.value });
const plain = (v) => formatPlain(v, { lang: lang.value });
</script>

<template>
    <ReportShell name="mortgage" :filters="filters" :branches="branches" :can="can" as-of-only>
        <div class="zj-grid cols-4">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.loans') }} ({{ plain(report.as_of) }})</div><div class="zj-stat-v zj-num">{{ plain(report.count) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.outstanding') }}</div><div class="zj-stat-v zj-num">{{ money(report.totals.principal_outstanding) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.interestDue') }}</div><div class="zj-stat-v zj-num">{{ money(report.totals.interest_due) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('reports.attention') }}</div><div class="zj-stat-v zj-num">{{ plain(report.attention.length) }}</div></div>
        </div>
        <section class="zj-card rp-sec">
            <h2>{{ t('reports.loans') }}</h2>
            <p v-if="!report.rows.length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.loan') }}</th><th>{{ t('reports.customer') }}</th><th>{{ t('reports.branch') }}</th><th>{{ t('reports.maturity') }}</th><th>{{ t('reports.status') }}</th><th class="r">{{ t('reports.outstanding') }}</th><th class="r">{{ t('reports.interestDue') }}</th><th class="r">{{ t('reports.payable') }}</th></tr></thead>
                <tbody><tr v-for="r in report.rows" :key="r.id">
                    <td><Link :href="route('app.mortgages.show', r.id)" class="zj-num">{{ r.number }}</Link></td><td>{{ r.party }}</td><td>{{ r.branch }}</td><td>{{ plain(r.maturity_date) }}</td>
                    <td><span class="zj-badge" :class="{ 'is-warn': r.flag !== 'active' }">{{ t(`reports.flag.${r.flag}`) }}</span></td>
                    <td class="r zj-num">{{ money(r.principal_outstanding) }}</td><td class="r zj-num">{{ money(r.interest_due) }}</td><td class="r zj-num">{{ money(r.payable) }}</td>
                </tr></tbody>
            </table></div>
        </section>
    </ReportShell>
</template>

<style scoped>
.rp-sec { margin-top: 16px; }
.rp-sec h2 { font-size: 15px; margin: 12px 16px 8px; }
</style>
