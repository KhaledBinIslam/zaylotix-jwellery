<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput, formatMoney } from '@/support/format';

const props = defineProps({
    accounts: Array, journals: Object, trialBalance: Object, incomeStatement: Object, balanceSheet: Object,
    filters: Object, branches: { type: Array, default: () => [] }, lockedThrough: { type: String, default: null }, can: Object,
});
const { t, lang } = useI18n();
const m = (v) => formatMoney(v, { lang: lang.value });
const accName = (a) => (lang.value === 'en' ? a.name_en : a.name_bn);
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`);

const tab = ref('tb');
const f = ref({ as_of: props.filters.as_of, from: props.filters.from, to: props.filters.to, branch: props.filters.branch || '' });
const apply = () => router.get(route('app.accounts.index'), { ...f.value, branch: f.value.branch || undefined }, { preserveState: true });

const moneyAccounts = props.accounts.filter((a) => a.unit === 'money' && a.is_active && !a.is_memo && !['customer', 'supplier', 'karigar', 'employee', 'partner'].includes(a.party_type));
const manual = useForm({ client_uuid: newUuid(), reason: '', money: [{ account_id: '', debit: '', credit: '' }, { account_id: '', debit: '', credit: '' }] });
const addLine = () => manual.money.push({ account_id: '', debit: '', credit: '' });
const submitManual = () => manual.post(route('app.accounts.manual'), { preserveScroll: true, onSuccess: () => { manual.reset(); manual.client_uuid = newUuid(); } });
const lock = useForm({ locked_through: props.lockedThrough || '' });
const submitLock = () => lock.patch(route('app.accounts.lock'), { preserveScroll: true });
const tabs = ['tb', 'is', 'bs', 'journals', 'chart'];
</script>

<template>
    <Head :title="t('accounts.title')" />
    <AppLayout :title="t('accounts.title')">
        <div class="zj-pagehead"><div><h1>{{ t('accounts.title') }}</h1></div></div>

        <form class="zj-card zj-card-b" style="margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:end" @submit.prevent="apply">
            <label>{{ t('accounts.asOf') }}<input v-model="f.as_of" type="date" class="zj-field"></label>
            <label>{{ t('ledger.from') }}<input v-model="f.from" type="date" class="zj-field"></label>
            <label>{{ t('ledger.to') }}<input v-model="f.to" type="date" class="zj-field"></label>
            <label v-if="branches.length">{{ t('accounts.branch') }}
                <select v-model="f.branch" class="zj-select"><option value="">{{ t('accounts.allBranches') }}</option><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></select>
            </label>
            <button class="zj-btn" type="submit">{{ t('ledger.filter') }}</button>
        </form>

        <div class="zj-seg" style="margin-bottom:12px" role="tablist">
            <button v-for="k in tabs" :key="k" type="button" role="tab" :aria-selected="tab === k" :class="{ 'is-on': tab === k }" @click="tab = k">{{ t('accounts.tab.' + k) }}</button>
        </div>

        <div v-if="tab === 'tb'" class="zj-card">
            <div class="zj-card-h">{{ t('accounts.tab.tb') }} — <span :class="trialBalance.balanced ? '' : 'zj-muted'">{{ trialBalance.balanced ? t('accounts.balanced') : t('accounts.unbalanced') }}</span></div>
            <div class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('accounts.col.code') }}</th><th>{{ t('accounts.col.name') }}</th><th>{{ t('ledger.col.debit') }}</th><th>{{ t('ledger.col.credit') }}</th></tr></thead>
                <tbody>
                    <tr v-for="r in trialBalance.rows" :key="r.code"><td>{{ r.code }}</td><td>{{ r.name }}</td><td class="zj-num">{{ m(r.debit) }}</td><td class="zj-num">{{ m(r.credit) }}</td></tr>
                    <tr><td></td><td><b>{{ t('accounts.total') }}</b></td><td class="zj-num"><b>{{ m(trialBalance.debit) }}</b></td><td class="zj-num"><b>{{ m(trialBalance.credit) }}</b></td></tr>
                </tbody>
            </table></div>
        </div>

        <div v-if="tab === 'is'" class="zj-card">
            <div class="zj-card-h">{{ t('accounts.tab.is') }}</div>
            <div class="zj-card-b">
                <b>{{ t('accounts.income') }}</b>
                <div v-for="l in incomeStatement.income" :key="l.code" class="zj-row"><span>{{ l.name }}</span><span class="zj-num">{{ m(l.amount) }}</span></div>
                <div class="zj-row"><b>{{ t('accounts.total') }}</b><b class="zj-num">{{ m(incomeStatement.total_income) }}</b></div>
                <b>{{ t('accounts.expense') }}</b>
                <div v-for="l in incomeStatement.expense" :key="l.code" class="zj-row"><span>{{ l.name }}</span><span class="zj-num">{{ m(l.amount) }}</span></div>
                <div class="zj-row"><b>{{ t('accounts.total') }}</b><b class="zj-num">{{ m(incomeStatement.total_expense) }}</b></div>
                <div class="zj-row"><b>{{ t('accounts.netProfit') }}</b><b class="zj-num">{{ m(incomeStatement.net_profit) }}</b></div>
            </div>
        </div>

        <div v-if="tab === 'bs'" class="zj-card">
            <div class="zj-card-h">{{ t('accounts.tab.bs') }} — {{ balanceSheet.balanced ? t('accounts.balanced') : t('accounts.unbalanced') }}</div>
            <div class="zj-card-b">
                <template v-for="[key, rows, total] in [['assets', balanceSheet.assets, balanceSheet.total_assets], ['liabilities', balanceSheet.liabilities, balanceSheet.total_liabilities], ['equity', balanceSheet.equity, balanceSheet.total_equity]]" :key="key">
                    <b>{{ t('accounts.' + key) }}</b>
                    <div v-for="l in rows" :key="l.code" class="zj-row"><span>{{ l.name }}</span><span class="zj-num">{{ m(l.amount) }}</span></div>
                    <div class="zj-row"><b>{{ t('accounts.total') }}</b><b class="zj-num">{{ m(total) }}</b></div>
                </template>
                <div class="zj-row"><span>{{ t('accounts.periodProfit') }}</span><span class="zj-num">{{ m(balanceSheet.period_profit) }}</span></div>
            </div>
        </div>

        <div v-if="tab === 'journals'">
            <div class="zj-card" style="margin-bottom:12px"><div class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('accounts.journal.no') }}</th><th>{{ t('ledger.col.date') }}</th><th>{{ t('ledger.col.memo') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="j in journals.data" :key="j.id">
                        <td>{{ j.number }}</td><td>{{ j.accounting_date }}</td>
                        <td>{{ j.memo }} <span v-if="j.reversal_of_id" class="zj-badge">{{ t('accounts.journal.reversal') }}</span></td>
                        <td><Link class="zj-btn zj-btn--sm" :href="route('app.accounts.show', j.id)">{{ t('accounts.journal.view') }}</Link></td>
                    </tr>
                </tbody>
            </table></div></div>
            <Pagination :links="journals.links" />

            <form v-if="can.journal" class="zj-card zj-card-b" @submit.prevent="submitManual">
                <b>{{ t('accounts.manual') }}</b>
                <p class="zj-muted">{{ t('accounts.manual.help') }}</p>
                <div v-for="(l, i) in manual.money" :key="i" style="display:grid;grid-template-columns:2fr 1fr 1fr;gap:8px;margin-bottom:6px">
                    <select v-model="l.account_id" class="zj-select" :aria-label="t('accounts.manual.account')"><option value="">{{ t('accounts.manual.account') }}</option><option v-for="a in moneyAccounts" :key="a.id" :value="a.id">{{ a.code }} {{ accName(a) }}</option></select>
                    <input v-model="l.debit" class="zj-field" inputmode="decimal" :placeholder="t('accounts.manual.debit')" @input="l.debit = cleanNumberInput(l.debit)">
                    <input v-model="l.credit" class="zj-field" inputmode="decimal" :placeholder="t('accounts.manual.credit')" @input="l.credit = cleanNumberInput(l.credit)">
                </div>
                <button class="zj-btn zj-btn--sm" type="button" @click="addLine">{{ t('accounts.manual.line') }}</button>
                <label>{{ t('ledger.reason') }}<input v-model="manual.reason" class="zj-field"></label>
                <div v-for="(msg, k) in manual.errors" :key="k" class="zj-alert" role="alert">{{ msg }}</div>
                <button class="zj-btn zj-btn--primary" :disabled="manual.processing" type="submit">{{ t('ledger.save') }}</button>
            </form>
        </div>

        <div v-if="tab === 'chart'" class="zj-card"><div class="zj-tablewrap"><table class="zj-table">
            <thead><tr><th>{{ t('accounts.col.code') }}</th><th>{{ t('accounts.col.name') }}</th><th>{{ t('accounts.col.type') }}</th><th>{{ t('accounts.col.unit') }}</th><th>{{ t('accounts.active') }}</th></tr></thead>
            <tbody>
                <tr v-for="a in accounts" :key="a.id"><td>{{ a.code }}</td><td>{{ accName(a) }}</td><td>{{ t('accounts.type.' + a.type) }}</td><td>{{ t('accounts.unit.' + a.unit) }}</td><td>{{ a.is_active ? '✓' : '—' }}</td></tr>
            </tbody>
        </table></div></div>

        <form v-if="can.owner" class="zj-card zj-card-b" style="margin-top:16px" @submit.prevent="submitLock">
            <b>{{ t('accounts.lock') }}</b>
            <p class="zj-muted">{{ t('accounts.lock.help') }} <span v-if="!lockedThrough">({{ t('accounts.lock.none') }})</span></p>
            <input v-model="lock.locked_through" type="date" class="zj-field" :aria-label="t('accounts.lock')">
            <div v-for="(msg, k) in lock.errors" :key="k" class="zj-alert" role="alert">{{ msg }}</div>
            <button class="zj-btn" :disabled="lock.processing" type="submit">{{ t('ledger.save') }}</button>
        </form>
    </AppLayout>
</template>
