<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, formatPlain } from '@/support/format';

/** Custom orders with the advance held and the promised date — all from the server. */
const props = defineProps({ orders: Object, filters: Object, can: Object });
const { t, lang } = useI18n();
const money = (v) => (v === null || v === undefined ? '—' : formatMoney(v, { scale: 2, lang: lang.value }));
const plain = (v) => formatPlain(v ?? '', { lang: lang.value });
const f = reactive({ status: props.filters.status || '', q: props.filters.q || '' });
function apply() {
    const q = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('app.orders.index'), q, { preserveState: true, replace: true });
}
</script>

<template>
    <Head :title="t('co.title')" />
    <AppLayout :title="t('co.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('co.title') }}</h1><p>{{ t('co.subtitle') }}</p></div>
            <div class="zj-actions"><Link v-if="can.create" :href="route('app.orders.create')" class="zj-btn zj-btn--primary">{{ t('co.new') }}</Link></div>
        </div>

        <form class="zj-card zj-card-b co-filters" role="search" @submit.prevent="apply">
            <label class="zj-field">{{ t('co.status') }}
                <select v-model="f.status">
                    <option value="">{{ t('co.filterAll') }}</option>
                    <option v-for="s in ['open', 'ready', 'delivered', 'cancelled']" :key="s" :value="s">{{ t(`co.status.${s}`) }}</option>
                </select>
            </label>
            <label class="zj-field">{{ t('co.search') }}<input v-model="f.q" type="search" :placeholder="t('co.search')"></label>
            <button class="zj-btn" type="submit">{{ t('co.show') }}</button>
        </form>

        <div v-if="!orders.data.length" class="zj-card zj-empty">{{ t('co.empty') }}</div>
        <div v-else class="zj-card zj-tablewrap">
            <table class="zj-table">
                <thead><tr>
                    <th>{{ t('co.number') }}</th><th>{{ t('co.customer') }}</th><th>{{ t('co.description') }}</th><th>{{ t('co.orderDate') }}</th>
                    <th>{{ t('co.promisedDate') }}</th><th class="r">{{ t('co.advanceReceived') }}</th><th class="r">{{ t('co.advanceOutstanding') }}</th><th></th>
                </tr></thead>
                <tbody>
                    <tr v-for="o in orders.data" :key="o.id">
                        <td><Link :href="route('app.orders.show', o.id)" class="zj-num">{{ o.number }}</Link><br><span class="zj-muted">{{ o.branch || '' }}</span></td>
                        <td>{{ o.party ? o.party.name : '' }}<br><span v-if="o.party" class="zj-num zj-muted">{{ o.party.phone || '' }}</span></td>
                        <td>{{ o.description }}</td>
                        <td class="zj-num">{{ plain(o.order_date) }}</td>
                        <td class="zj-num">{{ o.promised_date ? plain(o.promised_date) : '—' }} <span v-if="o.overdue" class="zj-badge is-warn">{{ t('co.overdue') }}</span></td>
                        <td class="r zj-num">{{ money(o.advance_received) }}</td>
                        <td class="r zj-num">{{ money(o.advance_outstanding) }}</td>
                        <td><span class="zj-badge">{{ t(`co.status.${o.status}`) }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pagination :links="orders.links" />
    </AppLayout>
</template>

<style scoped>
.co-filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 16px; }
.co-filters .zj-field { flex: 1 1 160px; }
</style>
