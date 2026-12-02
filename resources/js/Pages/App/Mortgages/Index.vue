<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, formatPlain } from '@/support/format';

/** Mortgages with outstanding principal / interest and the due / overdue flag, all computed by the server as of today. */
const props = defineProps({ mortgages: Object, filters: Object, today: String, can: Object });
const { t, lang } = useI18n();
const money = (v) => (v === null || v === undefined ? '—' : formatMoney(v, { scale: 2, lang: lang.value }));
const f = reactive({ status: props.filters.status || '', q: props.filters.q || '' });
function apply() {
    const q = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('app.mortgages.index'), q, { preserveState: true, replace: true });
}
const flagClass = (flag) => (flag === 'overdue' ? 'is-warn' : flag === 'matured' || flag === 'due_soon' ? 'is-info' : '');
</script>

<template>
    <Head :title="t('mortgage.title')" />
    <AppLayout :title="t('mortgage.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('mortgage.title') }}</h1><p>{{ t('mortgage.subtitle') }}</p></div>
            <div class="zj-actions"><Link v-if="can.create" :href="route('app.mortgages.create')" class="zj-btn zj-btn--primary">{{ t('mortgage.new') }}</Link></div>
        </div>

        <form class="zj-card zj-card-b mg-filters" role="search" @submit.prevent="apply">
            <label class="zj-field">{{ t('mortgage.status.active') }}
                <select v-model="f.status">
                    <option value="">{{ t('mortgage.filterAll') }}</option>
                    <option v-for="s in ['active', 'redeemed', 'forfeited', 'cancelled']" :key="s" :value="s">{{ t(`mortgage.status.${s}`) }}</option>
                </select>
            </label>
            <label class="zj-field">{{ t('mortgage.search') }}<input v-model="f.q" type="search" :placeholder="t('mortgage.search')"></label>
            <button class="zj-btn" type="submit">{{ t('mortgage.show') }}</button>
        </form>

        <div v-if="!mortgages.data.length" class="zj-card zj-empty">{{ t('mortgage.empty') }}</div>
        <div v-else class="zj-card zj-tablewrap">
            <table class="zj-table">
                <thead><tr>
                    <th>{{ t('mortgage.number') }}</th><th>{{ t('mortgage.customer') }}</th><th>{{ t('mortgage.start') }}</th><th>{{ t('mortgage.maturity') }}</th>
                    <th class="r">{{ t('mortgage.principalOutstanding') }}</th><th class="r">{{ t('mortgage.interestDue') }}</th><th class="r">{{ t('mortgage.payable') }}</th><th></th>
                </tr></thead>
                <tbody>
                    <tr v-for="m in mortgages.data" :key="m.id">
                        <td><Link :href="route('app.mortgages.show', m.id)" class="zj-num">{{ m.number }}</Link><br><span class="zj-muted">{{ m.branch || '' }}</span></td>
                        <td>{{ m.party ? m.party.name : '' }}<br><span v-if="m.party" class="zj-num zj-muted">{{ m.party.phone }}</span></td>
                        <td class="zj-num">{{ formatPlain(m.start_date, { lang }) }}</td>
                        <td class="zj-num">{{ formatPlain(m.maturity_date, { lang }) }}</td>
                        <td class="r zj-num">{{ money(m.principal_outstanding) }}</td>
                        <td class="r zj-num">{{ money(m.interest_due) }}</td>
                        <td class="r zj-num"><b>{{ money(m.payable) }}</b></td>
                        <td>
                            <span v-if="m.status !== 'active'" class="zj-badge">{{ t(`mortgage.status.${m.status}`) }}</span>
                            <span v-else :class="['zj-badge', flagClass(m.flag)]">{{ t(`mortgage.flag.${m.flag}`) }}</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pagination :links="mortgages.links" />
    </AppLayout>
</template>

<style scoped>
.mg-filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 16px; }
.mg-filters .zj-field { flex: 1 1 160px; }
</style>
