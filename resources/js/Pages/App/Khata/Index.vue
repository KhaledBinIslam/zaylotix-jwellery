<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput, formatMoney } from '@/support/format';

const props = defineProps({ book: Object, date: String, digital: Boolean, expenseCategories: Array, methods: Array, can: Object });
const { t, lang } = useI18n();
const m = (v) => formatMoney(v, { lang: lang.value });
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`);

const day = ref(props.date);
const withDigital = ref(props.digital);
const reload = () => router.get(route('app.khata.index'), { date: day.value, digital: withDigital.value ? 1 : undefined }, { preserveState: true });

const entry = useForm({ client_uuid: newUuid(), date: props.date, type: 'expense', category: 'rent', method: 'cash', amount: '', memo: '' });
const submitEntry = () => entry.transform((d) => ({ ...d, date: props.date })).post(route('app.khata.store'), {
    preserveScroll: true,
    onSuccess: () => { entry.reset('amount', 'memo'); entry.client_uuid = newUuid(); },
});
const closeF = useForm({ date: props.date, counted: '', reason: '' });
const submitClose = () => closeF.transform((d) => ({ ...d, date: props.date })).post(route('app.khata.close'), { preserveScroll: true, onSuccess: () => closeF.reset('counted', 'reason') });
</script>

<template>
    <Head :title="t('khata.title')" />
    <AppLayout :title="t('khata.title')">
        <div class="zj-pagehead"><div><h1>{{ t('khata.title') }}</h1></div></div>

        <form class="zj-card zj-card-b" style="margin-bottom:16px;display:flex;gap:12px;flex-wrap:wrap;align-items:end" @submit.prevent="reload">
            <label>{{ t('khata.date') }}<input v-model="day" type="date" class="zj-field"></label>
            <label style="display:flex;gap:6px;align-items:center"><input v-model="withDigital" type="checkbox"> {{ t('khata.digital') }}</label>
            <button class="zj-btn" type="submit">{{ t('ledger.filter') }}</button>
        </form>

        <div class="zj-grid cols-4" style="margin-bottom:16px">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('khata.opening') }}</div><div class="zj-stat-v">{{ m(book.opening) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('khata.receipts') }}</div><div class="zj-stat-v">{{ m(book.receipts) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('khata.payments') }}</div><div class="zj-stat-v">{{ m(book.payments) }}</div></div>
            <div class="zj-card zj-stat is-accent"><div class="zj-stat-l">{{ t('khata.closing') }}</div><div class="zj-stat-v">{{ m(book.closing) }}</div></div>
        </div>

        <div class="zj-card" style="margin-bottom:16px">
            <div class="zj-card-h">{{ t('khata.rows') }}</div>
            <div v-if="!book.rows.length" class="zj-empty">{{ t('khata.empty') }}</div>
            <div v-else class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr><th>#</th><th>{{ t('ledger.col.memo') }}</th><th>{{ t('khata.receipts') }}</th><th>{{ t('khata.payments') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="(r, i) in book.rows" :key="i">
                            <td>{{ r.number }}</td><td>{{ r.memo }}</td>
                            <td class="zj-num">{{ r.receipt ? m(r.receipt) : '' }}</td><td class="zj-num">{{ r.payment ? m(r.payment) : '' }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div v-if="can.manage" class="zj-grid cols-2">
            <form class="zj-card zj-card-b" @submit.prevent="submitEntry">
                <b>{{ t('khata.entry') }}</b>
                <label>{{ t('khata.type') }}<select v-model="entry.type" class="zj-select"><option value="expense">{{ t('khata.expense') }}</option><option value="income">{{ t('khata.income') }}</option></select></label>
                <label v-if="entry.type === 'expense'">{{ t('khata.category') }}
                    <select v-model="entry.category" class="zj-select"><option v-for="c in expenseCategories" :key="c" :value="c">{{ t('khata.cat.' + c) }}</option></select>
                </label>
                <label>{{ t('ledger.collect.method') }}<select v-model="entry.method" class="zj-select"><option v-for="k in methods" :key="k" :value="k">{{ t('ledger.method.' + k) }}</option></select></label>
                <label>{{ t('ledger.adjust.amount') }}<input v-model="entry.amount" class="zj-field" inputmode="decimal" @input="entry.amount = cleanNumberInput(entry.amount)"></label>
                <label>{{ t('khata.memo') }}<input v-model="entry.memo" class="zj-field"></label>
                <div v-for="(msg, k) in entry.errors" :key="k" class="zj-alert" role="alert">{{ msg }}</div>
                <button class="zj-btn zj-btn--primary" :disabled="entry.processing" type="submit">{{ t('ledger.save') }}</button>
            </form>

            <form class="zj-card zj-card-b" @submit.prevent="submitClose">
                <b>{{ t('khata.close') }}</b>
                <p class="zj-muted">{{ t('khata.close.help') }}</p>
                <label>{{ t('khata.counted') }}<input v-model="closeF.counted" class="zj-field" inputmode="decimal" @input="closeF.counted = cleanNumberInput(closeF.counted)"></label>
                <label>{{ t('ledger.reason') }}<input v-model="closeF.reason" class="zj-field"></label>
                <div v-for="(msg, k) in closeF.errors" :key="k" class="zj-alert" role="alert">{{ msg }}</div>
                <button class="zj-btn" :disabled="closeF.processing" type="submit">{{ t('ledger.save') }}</button>
            </form>
        </div>
    </AppLayout>
</template>
