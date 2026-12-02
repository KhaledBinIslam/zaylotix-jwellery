<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, formatPlain } from '@/support/format';

const props = defineProps({ parties: Object, filters: { type: Object, default: () => ({}) } });
const { t, lang } = useI18n();
const q = ref(props.filters?.q || "");
const search = () => router.get(route('app.ledger.index'), { q: q.value || undefined }, { preserveState: true, replace: true });
const money = (v) => formatMoney(v, { lang: lang.value });
const trim = (v) => String(v).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
const gold = (rows) => (rows.length ? rows.map((r) => `${formatPlain(trim(r.fine), { lang: lang.value })} g ${t('ledger.fineShort')} ${r.purity}`).join(', ') : '—');
</script>

<template>
    <Head :title="t('ledger.title')" />
    <AppLayout :title="t('ledger.title')">
        <div class="zj-pagehead"><div><h1>{{ t('ledger.title') }}</h1></div></div>

        <form class="zj-card zj-card-b" style="margin-bottom:14px" @submit.prevent="search">
            <label class="zj-sr" for="ledger-q">{{ t('ledger.search') }}</label>
            <input id="ledger-q" v-model="q" class="zj-field" type="search" :placeholder="t('ledger.search')">
        </form>

        <div v-if="!parties.data.length" class="zj-empty">{{ t('ledger.empty') }}</div>
        <div v-else class="zj-tablewrap">
            <table class="zj-table">
                <thead>
                    <tr>
                        <th>{{ t('ledger.name') }}</th><th>{{ t('ledger.due') }}</th><th>{{ t('ledger.advance') }}</th>
                        <th>{{ t('ledger.goldDue') }}</th><th>{{ t('ledger.goldDeposit') }}</th><th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in parties.data" :key="p.id">
                        <td><b>{{ p.name }}</b><div class="zj-muted">{{ p.phone }}</div></td>
                        <td class="zj-num">{{ money(p.due) }}</td>
                        <td class="zj-num">{{ money(p.advance) }}</td>
                        <td class="zj-num">{{ gold(p.gold_due) }}</td>
                        <td class="zj-num">{{ gold(p.gold_deposit) }}</td>
                        <td><Link class="zj-btn zj-btn--sm" :href="route('app.ledger.show', p.id)">{{ t('ledger.open') }}</Link></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pagination :links="parties.links" />
    </AppLayout>
</template>
