<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, formatPlain } from '@/support/format';

/** Issued invoices with date / status / number-or-customer filters. The totals are the server's (posted invoices only). */
const props = defineProps({ invoices: Object, filters: Object, totals: Object, can: Object });
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const f = reactive({ from: props.filters.from || '', to: props.filters.to || '', status: props.filters.status || '', q: props.filters.q || '' });
function apply() {
    const q = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('app.invoices.index'), q, { preserveState: true, replace: true });
}
</script>

<template>
    <Head :title="t('invoices.title')" />
    <AppLayout :title="t('invoices.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('invoices.title') }}</h1><p>{{ t('invoices.subtitle') }}</p></div>
            <div class="zj-actions"><Link v-if="can.sell" :href="route('app.pos.index')" class="zj-btn zj-btn--primary">{{ t('invoices.newSale') }}</Link></div>
        </div>

        <form class="zj-card zj-card-b inv-filters" role="search" @submit.prevent="apply">
            <label class="zj-field">{{ t('invoices.from') }}<input v-model="f.from" type="date"></label>
            <label class="zj-field">{{ t('invoices.to') }}<input v-model="f.to" type="date"></label>
            <label class="zj-field">{{ t('invoices.status') }}
                <select v-model="f.status"><option value="">{{ t('invoices.all') }}</option><option value="posted">{{ t('invoices.status.posted') }}</option><option value="cancelled">{{ t('invoices.status.cancelled') }}</option></select>
            </label>
            <label class="zj-field">{{ t('invoices.search') }}<input v-model="f.q" type="search" :placeholder="t('invoices.search')"></label>
            <button class="zj-btn" type="submit">{{ t('invoices.filter') }}</button>
        </form>

        <div class="zj-grid cols-3">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('invoices.totals', { count: formatPlain(String(totals.count), { lang }) }) }}</div><div class="zj-stat-v zj-num">{{ money(totals.grand_total) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('sales.paid') }}</div><div class="zj-stat-v zj-num">{{ money(totals.paid_total) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('sales.due') }}</div><div class="zj-stat-v zj-num">{{ money(totals.due_total) }}</div></div>
        </div>

        <div v-if="!invoices.data.length" class="zj-card zj-empty">{{ t('invoices.none') }}</div>
        <div v-else class="zj-card zj-tablewrap">
            <table class="zj-table">
                <thead><tr><th>{{ t('invoices.number') }}</th><th>{{ t('invoices.date') }}</th><th>{{ t('pos.customer') }}</th><th>{{ t('invoices.branch') }}</th><th>{{ t('invoices.status') }}</th><th class="r">{{ t('sales.grandTotal') }}</th><th class="r">{{ t('sales.due') }}</th></tr></thead>
                <tbody>
                    <tr v-for="i in invoices.data" :key="i.id">
                        <td><Link :href="route('app.invoices.show', i.id)" class="zj-num">{{ i.number }}</Link></td>
                        <td class="zj-num">{{ formatPlain(i.issue_date, { lang }) }}</td>
                        <td>{{ i.party ? i.party.name : t('invoices.walkIn') }}</td>
                        <td>{{ i.branch || '—' }}</td>
                        <td><span :class="['zj-badge', i.status === 'cancelled' ? 'is-warn' : '']">{{ t(`invoices.status.${i.status}`) }}</span></td>
                        <td class="r zj-num">{{ money(i.grand_total) }}</td>
                        <td class="r zj-num">{{ money(i.due_total) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pagination :links="invoices.links" />
    </AppLayout>
</template>

<style scoped>
.inv-filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 16px; }
.inv-filters .zj-field { flex: 1 1 160px; }
</style>
