<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, formatPlain } from '@/support/format';

/** Work orders with gold still with the karigar, wastage against the limit and wages owed — all from the server. */
const props = defineProps({ orders: Object, filters: Object, can: Object });
const { t, lang } = useI18n();
const money = (v) => (v === null || v === undefined ? '—' : formatMoney(v, { scale: 2, lang: lang.value }));
const plain = (v) => formatPlain(v ?? '', { lang: lang.value });
const f = reactive({ status: props.filters.status || '', q: props.filters.q || '' });
function apply() {
    const q = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('app.workOrders.index'), q, { preserveState: true, replace: true });
}
</script>

<template>
    <Head :title="t('wo.title')" />
    <AppLayout :title="t('wo.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('wo.title') }}</h1><p>{{ t('wo.subtitle') }}</p></div>
            <div class="zj-actions"><Link v-if="can.create" :href="route('app.workOrders.create')" class="zj-btn zj-btn--primary">{{ t('wo.new') }}</Link></div>
        </div>

        <form class="zj-card zj-card-b wo-filters" role="search" @submit.prevent="apply">
            <label class="zj-field">{{ t('wo.status') }}
                <select v-model="f.status">
                    <option value="">{{ t('wo.filterAll') }}</option>
                    <option v-for="s in ['open', 'completed', 'cancelled']" :key="s" :value="s">{{ t(`wo.status.${s}`) }}</option>
                </select>
            </label>
            <label class="zj-field">{{ t('wo.search') }}<input v-model="f.q" type="search" :placeholder="t('wo.search')"></label>
            <button class="zj-btn" type="submit">{{ t('wo.show') }}</button>
        </form>

        <div v-if="!orders.data.length" class="zj-card zj-empty">{{ t('wo.empty') }}</div>
        <div v-else class="zj-card zj-tablewrap">
            <table class="zj-table">
                <thead><tr>
                    <th>{{ t('wo.number') }}</th><th>{{ t('wo.karigar') }}</th><th>{{ t('wo.description') }}</th><th>{{ t('wo.orderDate') }}</th>
                    <th class="r">{{ t('wo.issued') }}</th><th class="r">{{ t('wo.remaining') }}</th><th class="r">{{ t('wo.wastage') }}</th><th class="r">{{ t('wo.wageDue') }}</th><th></th>
                </tr></thead>
                <tbody>
                    <tr v-for="o in orders.data" :key="o.id">
                        <td><Link :href="route('app.workOrders.show', o.id)" class="zj-num">{{ o.number }}</Link><br><span class="zj-muted">{{ o.branch || '' }}</span></td>
                        <td>{{ o.party ? o.party.name : '' }}<br><span v-if="o.party" class="zj-num zj-muted">{{ o.party.phone || '' }}</span></td>
                        <td>{{ o.description }}</td>
                        <td class="zj-num">{{ plain(o.order_date) }}<br><span v-if="o.expected_return_date" class="zj-muted">{{ t('wo.expected') }}: {{ plain(o.expected_return_date) }}</span></td>
                        <td class="r"><WeightText :weight="o.issued_fine" compact /></td>
                        <td class="r"><WeightText :weight="o.remaining_fine" compact /></td>
                        <td class="r zj-num"><span v-if="o.wastage_percent !== null" :class="o.over_limit ? 'zj-badge is-warn' : ''">{{ t('wo.wastageVsLimit', { percent: plain(o.wastage_percent), allowed: plain(o.allowed_percent) }) }}</span><span v-else>—</span></td>
                        <td class="r zj-num">{{ money(o.wage_due) }}</td>
                        <td><span class="zj-badge">{{ t(`wo.status.${o.status}`) }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pagination :links="orders.links" />
    </AppLayout>
</template>

<style scoped>
.wo-filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 16px; }
.wo-filters .zj-field { flex: 1 1 160px; }
</style>
