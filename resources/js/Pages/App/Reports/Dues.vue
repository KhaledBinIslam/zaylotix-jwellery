<script setup>
import { Link } from '@inertiajs/vue3';
import ReportShell from '@/Components/reports/ReportShell.vue';
import { useI18n } from '@/composables/useI18n';
import { formatGrams, formatMoney, formatPlain } from '@/support/format';

/** What customers owe (money and gold), aged FIFO as of the chosen date. */
const props = defineProps({ report: Object, filters: Object, branches: { type: Array, default: () => [] }, can: { type: Object, default: () => ({}) } });
const { t, lang } = useI18n();
const buckets = ['0_30', '31_90', '91_180', '181_365', '366_plus'];
const fmt = (unit, v) => (unit === 'money' ? formatMoney(v, { lang: lang.value }) : formatGrams(v, { lang: lang.value }));
const plain = (v) => formatPlain(v, { lang: lang.value });
const sections = [['money', 'reports.moneyDue'], ['gold', 'reports.goldDue']];
</script>

<template>
    <ReportShell name="dues" :filters="filters" :branches="branches" :can="can" as-of-only>
        <p class="zj-muted">{{ t('reports.fifoHint') }}</p>
        <section v-for="[unit, title] in sections" :key="unit" class="zj-card rp-sec">
            <h2>{{ t(title) }} <span class="zj-muted zj-num">{{ fmt(unit, props.report[unit].totals.balance) }}</span></h2>
            <p v-if="!props.report[unit].rows.length" class="zj-empty">{{ t('reports.empty') }}</p>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('reports.customer') }}</th><th class="r">{{ t('reports.balance') }}</th><th v-for="b in buckets" :key="b" class="r">{{ t(`reports.bucket.${b}`) }}</th><th>{{ t('reports.oldestOpen') }}</th></tr></thead>
                <tbody>
                    <tr v-for="r in props.report[unit].rows" :key="r.party_id">
                        <td><Link :href="route('app.ledger.show', r.party_id)">{{ r.name }}</Link></td>
                        <td class="r zj-num">{{ fmt(unit, r.balance) }}</td>
                        <td v-for="b in buckets" :key="b" class="r zj-num">{{ fmt(unit, r[b]) }}</td>
                        <td><Link :href="route('app.accounts.show', r.oldest_journal_id)" class="zj-num">{{ plain(r.oldest_date) }}</Link></td>
                    </tr>
                    <tr class="rp-total"><td>{{ t('reports.total') }}</td><td class="r zj-num">{{ fmt(unit, props.report[unit].totals.balance) }}</td><td v-for="b in buckets" :key="b" class="r zj-num">{{ fmt(unit, props.report[unit].totals[b]) }}</td><td></td></tr>
                </tbody>
            </table></div>
        </section>
    </ReportShell>
</template>

<style scoped>
.rp-sec { margin-top: 16px; }
.rp-sec h2 { font-size: 15px; margin: 12px 16px 8px; }
.rp-total td { font-weight: 600; }
</style>
