<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { formatMoney, formatPlain } from '@/support/format';

/** Old-gold transactions (purchases and exchanges) of the acting branch — every branch for the owner. */
const props = defineProps({ transactions: Object, filters: Object, can: Object });
const { t, lang } = useI18n();
useFlashToast();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const plain = (v) => formatPlain(v, { lang: lang.value });
const f = reactive({ ...props.filters });
function apply() { router.get(route('app.oldGold.index'), Object.fromEntries(Object.entries(f).filter(([, v]) => v)), { preserveState: true }); }
</script>

<template>
    <Head :title="t('oldgold.title')" />
    <AppLayout :title="t('oldgold.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('oldgold.title') }}</h1><p>{{ t('oldgold.subtitle') }}</p></div>
            <div class="zj-actions"><Link v-if="can.manage" :href="route('app.oldGold.create')" class="zj-btn zj-btn--primary">{{ t('oldgold.new') }}</Link></div>
        </div>

        <form class="zj-card zj-card-b og-filter" @submit.prevent="apply">
            <select v-model="f.type" :aria-label="t('oldgold.type')"><option value="">{{ t('oldgold.all') }}</option><option value="purchase">{{ t('oldgold.type.purchase') }}</option><option value="exchange">{{ t('oldgold.type.exchange') }}</option></select>
            <select v-model="f.status" :aria-label="t('oldgold.status.posted')"><option value="">{{ t('oldgold.all') }}</option><option value="posted">{{ t('oldgold.status.posted') }}</option><option value="cancelled">{{ t('oldgold.status.cancelled') }}</option></select>
            <input v-model="f.q" type="search" :placeholder="t('oldgold.search')" :aria-label="t('oldgold.search')">
            <button type="submit" class="zj-btn">{{ t('oldgold.filter') }}</button>
        </form>

        <section class="zj-card">
            <p v-if="!transactions.data.length" class="zj-empty">{{ t('oldgold.empty') }}</p>
            <div v-else class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr><th>{{ t('oldgold.number') }}</th><th>{{ t('oldgold.date') }}</th><th>{{ t('oldgold.type') }}</th><th>{{ t('oldgold.customer') }}</th><th>{{ t('oldgold.branch') }}</th><th class="r">{{ t('oldgold.totalValue') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="r in transactions.data" :key="r.id">
                            <td><Link :href="route('app.oldGold.show', r.id)" class="zj-num">{{ r.number }}</Link> <span v-if="r.status === 'cancelled'" class="zj-badge is-warn">{{ t('oldgold.status.cancelled') }}</span></td>
                            <td>{{ plain(r.date) }}</td>
                            <td>{{ t(`oldgold.type.${r.type}`) }}<span v-if="r.invoice_number" class="zj-muted zj-num"> · {{ r.invoice_number }}</span></td>
                            <td>{{ r.party ? r.party.name : '—' }}</td>
                            <td>{{ r.branch }}</td>
                            <td class="r zj-num">{{ money(r.total_value) }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </AppLayout>
</template>

<style scoped>
.og-filter { display: flex; flex-wrap: wrap; gap: 8px; margin: 16px 0; }
.og-filter input, .og-filter select { flex: 1 1 140px; min-width: 0; }
</style>
