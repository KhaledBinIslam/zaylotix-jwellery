<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput, formatMoney, formatPlain } from '@/support/format';

const props = defineProps({
    party: Object, summary: Object, money: Array, gold: Array, filters: { type: Object, default: () => ({}) },
    purities: { type: Array, default: () => [] }, can: Object,
});
const { t, lang } = useI18n();
const m = (v) => formatMoney(v, { lang: lang.value });
const g = (v) => formatPlain(String(v).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, ''), { lang: lang.value });
const pLabel = (p) => (lang.value === 'en' ? p.label_en : p.label_bn);
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`);
const accountName = (k) => ({ accounts_receivable: t('ledger.receivable'), customer_advances: t('ledger.advances'), customer_gold_due: t('ledger.goldDueAcc'), customer_gold_deposits: t('ledger.goldDepAcc') }[k] || k);

const range = ref({ from: props.filters.from || '', to: props.filters.to || '' });
const filter = () => router.get(route('app.ledger.show', props.party.id), { from: range.value.from || undefined, to: range.value.to || undefined }, { preserveState: true });

const open = ref(null); // 'collect' | 'adjust' | 'opening'
const collectF = useForm({ client_uuid: newUuid(), amount: '', method: 'cash', gold: [] });
const goldKind = ref('none');
const goldPurity = ref(props.purities[0]?.id ?? null);
const goldWeight = ref('');
const adjustF = useForm({ client_uuid: newUuid(), target: 'receivable', direction: 'increase', amount: '', purity_id: props.purities[0]?.id ?? null, weight: '', reason: '' });
const openingF = useForm({ kind: 'money', side: 'owes_shop', amount: '', purity_id: props.purities[0]?.id ?? null, weight: '' });

function done(form) { return { preserveScroll: true, onSuccess: () => { open.value = null; form.reset(); if (form.client_uuid !== undefined) form.client_uuid = newUuid(); } }; }
function submitCollect() {
    collectF.gold = goldKind.value === 'none' || goldWeight.value === '' ? [] : [{ kind: goldKind.value, purity_id: goldPurity.value, weight: goldWeight.value }];
    collectF.post(route('app.ledger.collect', props.party.id), done(collectF));
}
const submitAdjust = () => adjustF.post(route('app.ledger.adjust', props.party.id), done(adjustF));
const submitOpening = () => openingF.post(route('app.ledger.opening', props.party.id), done(openingF));
</script>

<template>
    <Head :title="party.name" />
    <AppLayout :title="party.name">
        <div class="zj-pagehead">
            <div><h1>{{ party.name }}</h1><p>{{ party.phone }}</p></div>
            <Link class="zj-btn zj-btn--sm" :href="route('app.ledger.index')">{{ t('ledger.back') }}</Link>
        </div>

        <div class="zj-grid cols-4" style="margin-bottom:16px">
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('ledger.due') }}</div><div class="zj-stat-v">{{ m(summary.due) }}</div></div>
            <div class="zj-card zj-stat"><div class="zj-stat-l">{{ t('ledger.advance') }}</div><div class="zj-stat-v">{{ m(summary.advance) }}</div></div>
            <div class="zj-card zj-stat">
                <div class="zj-stat-l">{{ t('ledger.goldDue') }}</div>
                <div v-for="r in summary.gold_due" :key="'d' + r.purity" class="zj-stat-v" style="font-size:18px">{{ g(r.fine) }} g · {{ r.purity }}</div>
                <div v-if="!summary.gold_due.length" class="zj-stat-s">{{ t('ledger.none') }}</div>
            </div>
            <div class="zj-card zj-stat">
                <div class="zj-stat-l">{{ t('ledger.goldDeposit') }}</div>
                <div v-for="r in summary.gold_deposit" :key="'p' + r.purity" class="zj-stat-v" style="font-size:18px">{{ g(r.fine) }} g · {{ r.purity }}</div>
                <div v-if="!summary.gold_deposit.length" class="zj-stat-s">{{ t('ledger.none') }}</div>
            </div>
        </div>

        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px">
            <button v-if="can.collect" class="zj-btn zj-btn--primary" type="button" @click="open = 'collect'">{{ t('ledger.collect') }}</button>
            <button v-if="can.adjust" class="zj-btn" type="button" @click="open = 'adjust'">{{ t('ledger.adjust') }}</button>
            <button v-if="can.adjust" class="zj-btn" type="button" @click="open = 'opening'">{{ t('ledger.openingBal') }}</button>
        </div>

        <form class="zj-card zj-card-b" style="margin-bottom:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:end" @submit.prevent="filter">
            <label>{{ t('ledger.from') }}<input v-model="range.from" type="date" class="zj-field"></label>
            <label>{{ t('ledger.to') }}<input v-model="range.to" type="date" class="zj-field"></label>
            <button class="zj-btn" type="submit">{{ t('ledger.filter') }}</button>
        </form>

        <div class="zj-card" style="margin-bottom:16px">
            <div class="zj-card-h">{{ t('ledger.moneySection') }}</div>
            <div v-for="a in money" :key="a.account" class="zj-card-b">
                <b>{{ accountName(a.account) }}</b> <span class="zj-muted">{{ t('ledger.opening') }}: {{ m(a.opening) }} · {{ t('ledger.closing') }}: {{ m(a.closing) }}</span>
                <div class="zj-tablewrap">
                    <table class="zj-table">
                        <thead><tr><th>{{ t('ledger.col.date') }}</th><th>{{ t('ledger.col.memo') }}</th><th>{{ t('ledger.col.debit') }}</th><th>{{ t('ledger.col.credit') }}</th><th>{{ t('ledger.col.balance') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="(r, i) in a.rows" :key="i">
                                <td>{{ r.date }}</td><td>{{ r.memo }}</td><td class="zj-num">{{ m(r.debit) }}</td><td class="zj-num">{{ m(r.credit) }}</td><td class="zj-num">{{ m(r.balance) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <div class="zj-card">
            <div class="zj-card-h">{{ t('ledger.goldSection') }}</div>
            <div v-for="a in gold" :key="a.account" class="zj-card-b">
                <b>{{ accountName(a.account) }}</b>
                <div class="zj-tablewrap">
                    <table class="zj-table">
                        <thead><tr><th>{{ t('ledger.col.date') }}</th><th>{{ t('ledger.col.memo') }}</th><th>{{ t('ledger.col.purity') }}</th><th>{{ t('ledger.col.in') }}</th><th>{{ t('ledger.col.out') }}</th><th>{{ t('ledger.col.balance') }}</th></tr></thead>
                        <tbody>
                            <tr v-for="(r, i) in a.rows" :key="i">
                                <td>{{ r.date }}</td><td>{{ r.memo }}</td><td>{{ r.purity }}</td>
                                <td class="zj-num">{{ g(r.fine_in) }}</td><td class="zj-num">{{ g(r.fine_out) }}</td><td class="zj-num">{{ g(r.balance_fine) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <Sheet :model-value="open === 'collect'" :title="t('ledger.collect')" @update:model-value="open = null">
            <form @submit.prevent="submitCollect">
                <label>{{ t('ledger.collect.amount') }}<input v-model="collectF.amount" class="zj-field" inputmode="decimal" @input="collectF.amount = cleanNumberInput(collectF.amount)"></label>
                <div v-if="collectF.errors.amount" class="zj-alert" role="alert">{{ collectF.errors.amount }}</div>
                <label>{{ t('ledger.collect.method') }}
                    <select v-model="collectF.method" class="zj-select">
                        <option v-for="k in ['cash', 'bank', 'bkash', 'nagad']" :key="k" :value="k">{{ t('ledger.method.' + k) }}</option>
                    </select>
                </label>
                <label>{{ t('ledger.collect.gold') }}
                    <select v-model="goldKind" class="zj-select">
                        <option value="none">{{ t('ledger.gold.none') }}</option>
                        <option v-for="k in ['deposit', 'settle_due', 'withdraw']" :key="k" :value="k">{{ t('ledger.gold.' + k) }}</option>
                    </select>
                </label>
                <template v-if="goldKind !== 'none'">
                    <label>{{ t('ledger.purity') }}
                        <select v-model="goldPurity" class="zj-select"><option v-for="p in purities" :key="p.id" :value="p.id">{{ pLabel(p) }}</option></select>
                    </label>
                    <label>{{ t('ledger.weightG') }}<input v-model="goldWeight" class="zj-field" inputmode="decimal" @input="goldWeight = cleanNumberInput(goldWeight)"></label>
                </template>
                <div v-for="(msg, k) in collectF.errors" :key="k" class="zj-alert" role="alert">{{ msg }}</div>
                <button class="zj-btn zj-btn--primary zj-btn--block" :disabled="collectF.processing" type="submit">{{ t('ledger.save') }}</button>
            </form>
        </Sheet>

        <Sheet :model-value="open === 'adjust'" :title="t('ledger.adjust')" @update:model-value="open = null">
            <form @submit.prevent="submitAdjust">
                <label>{{ t('ledger.adjust.target') }}
                    <select v-model="adjustF.target" class="zj-select">
                        <option v-for="k in ['receivable', 'gold_due', 'gold_deposit']" :key="k" :value="k">{{ t('ledger.adjust.' + k) }}</option>
                    </select>
                </label>
                <label>{{ t('ledger.adjust.direction') }}
                    <select v-model="adjustF.direction" class="zj-select"><option value="increase">{{ t('ledger.adjust.increase') }}</option><option value="decrease">{{ t('ledger.adjust.decrease') }}</option></select>
                </label>
                <label v-if="adjustF.target === 'receivable'">{{ t('ledger.adjust.amount') }}<input v-model="adjustF.amount" class="zj-field" inputmode="decimal" @input="adjustF.amount = cleanNumberInput(adjustF.amount)"></label>
                <template v-else>
                    <label>{{ t('ledger.purity') }}<select v-model="adjustF.purity_id" class="zj-select"><option v-for="p in purities" :key="p.id" :value="p.id">{{ pLabel(p) }}</option></select></label>
                    <label>{{ t('ledger.weightG') }}<input v-model="adjustF.weight" class="zj-field" inputmode="decimal" @input="adjustF.weight = cleanNumberInput(adjustF.weight)"></label>
                </template>
                <label>{{ t('ledger.reason') }}<textarea v-model="adjustF.reason" class="zj-field" rows="2"></textarea></label>
                <div v-for="(msg, k) in adjustF.errors" :key="k" class="zj-alert" role="alert">{{ msg }}</div>
                <button class="zj-btn zj-btn--primary zj-btn--block" :disabled="adjustF.processing" type="submit">{{ t('ledger.save') }}</button>
            </form>
        </Sheet>

        <Sheet :model-value="open === 'opening'" :title="t('ledger.openingBal')" @update:model-value="open = null">
            <form @submit.prevent="submitOpening">
                <label>{{ t('ledger.openingBal.kind') }}<select v-model="openingF.kind" class="zj-select"><option value="money">{{ t('ledger.kind.money') }}</option><option value="gold">{{ t('ledger.kind.gold') }}</option></select></label>
                <label>{{ t('ledger.openingBal.side') }}<select v-model="openingF.side" class="zj-select"><option value="owes_shop">{{ t('ledger.openingBal.owes_shop') }}</option><option value="shop_owes">{{ t('ledger.openingBal.shop_owes') }}</option></select></label>
                <label v-if="openingF.kind === 'money'">{{ t('ledger.adjust.amount') }}<input v-model="openingF.amount" class="zj-field" inputmode="decimal" @input="openingF.amount = cleanNumberInput(openingF.amount)"></label>
                <template v-else>
                    <label>{{ t('ledger.purity') }}<select v-model="openingF.purity_id" class="zj-select"><option v-for="p in purities" :key="p.id" :value="p.id">{{ pLabel(p) }}</option></select></label>
                    <label>{{ t('ledger.weightG') }}<input v-model="openingF.weight" class="zj-field" inputmode="decimal" @input="openingF.weight = cleanNumberInput(openingF.weight)"></label>
                </template>
                <div v-for="(msg, k) in openingF.errors" :key="k" class="zj-alert" role="alert">{{ msg }}</div>
                <button class="zj-btn zj-btn--primary zj-btn--block" :disabled="openingF.processing" type="submit">{{ t('ledger.save') }}</button>
            </form>
        </Sheet>
    </AppLayout>
</template>
