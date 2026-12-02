<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { confirmAsync } from '@/composables/useConfirm';
import { cleanNumberInput, formatMoney, formatPlain } from '@/support/format';

/**
 * One mortgage: snapshot, the library's statement and expected-interest schedule (server), history, and the action
 * sheets. Every amount shown is the server's; the browser never computes interest or payoff.
 */
const props = defineProps({
    mortgage: Object, statement: Object, schedule: Array, today: String, methods: Array, can: Object,
    statementOnly: { type: Boolean, default: false },
});
const { t, lang } = useI18n();
useFlashToast();
const money = (v) => (v === null || v === undefined ? '—' : formatMoney(v, { scale: 2, lang: lang.value }));
const plain = (v) => formatPlain(v ?? '', { lang: lang.value });
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`);

const open = ref('');
const toggle = (name) => { open.value = open.value === name ? '' : name; };
const asOf = ref(props.statement.as_of);
function viewAsOf() { router.get(route('app.mortgages.statement', props.mortgage.id), { as_of: asOf.value }, { preserveState: true }); }

const pay = useForm({ client_uuid: newUuid(), date: props.today, amount: '', method: 'cash', reference: '', allocation: '' });
const increase = useForm({ client_uuid: newUuid(), date: props.today, amount: '', method: 'cash', reference: '' });
const renew = useForm({ client_uuid: newUuid(), date: props.today, kind: 'extension', new_maturity: '', interest_settled: false, note: '' });
const redeem = useForm({ client_uuid: newUuid(), date: props.today, amount: props.statement.total_payable_to_redeem, method: 'cash', reference: '' });
const accrue = useForm({ date: props.today });
const forfeit = useForm({ client_uuid: newUuid(), date: props.today, reason: '' });
const cancel = useForm({ reason: '' });

const send = (form, name) => form.post(route(`app.mortgages.${name}`, props.mortgage.id), { preserveScroll: true, onSuccess: () => { open.value = ''; form.reset(); form.client_uuid = newUuid(); } });
async function doForfeit() {
    if (!(await confirmAsync(t('mortgage.forfeitConfirm', { number: props.mortgage.number })))) return;
    send(forfeit, 'forfeit');
}
async function doCancel() {
    if (!(await confirmAsync(t('mortgage.cancelConfirm', { number: props.mortgage.number })))) return;
    send(cancel, 'cancel');
}
const amountInput = (form, e) => { form.amount = cleanNumberInput(e.target.value); };
const rateText = (p) => (p.method === 'fixed_per_month' ? money(p.fixed_monthly_amount) : `${plain(p.monthly_rate_percent)}%`);
</script>

<template>
    <Head :title="t('mortgage.title') + ' ' + mortgage.number" />
    <AppLayout :title="t('mortgage.title')">
        <div class="zj-pagehead">
            <div>
                <h1><span class="zj-num">{{ mortgage.number }}</span> <span class="zj-badge">{{ t(`mortgage.status.${mortgage.status}`) }}</span>
                    <span v-if="mortgage.status === 'active'" :class="['zj-badge', statement.status === 'overdue' ? 'is-warn' : '']">{{ t(`mortgage.flag.${statement.status}`) }}</span></h1>
                <p>{{ mortgage.party ? mortgage.party.name : '' }}<span v-if="mortgage.party" class="zj-num"> · {{ mortgage.party.phone }}</span> · {{ mortgage.branch }}</p>
            </div>
            <div class="zj-actions">
                <Link :href="route('app.mortgages.index')" class="zj-btn">{{ t('mortgage.back') }}</Link>
                <a :href="route('app.mortgages.print', { mortgage: mortgage.id, doc: 'receipt' })" class="zj-btn">{{ t('mortgage.printReceipt') }}</a>
                <a :href="route('app.mortgages.print', { mortgage: mortgage.id, doc: 'agreement' })" class="zj-btn">{{ t('mortgage.printAgreement') }}</a>
            </div>
        </div>

        <p v-if="can.otherBranch" class="zj-alert">{{ t('mortgage.otherBranch') }}</p>
        <p v-if="mortgage.closed_on" class="zj-alert is-warn">{{ t('mortgage.closed', { date: plain(mortgage.closed_on), status: t(`mortgage.status.${mortgage.status}`), name: mortgage.closed_by || '—' }) }}<span v-if="mortgage.close_reason"> — {{ mortgage.close_reason }}</span></p>

        <section class="zj-card zj-card-b">
            <div class="zj-card-h">{{ t('mortgage.statement') }}</div>
            <form class="mg-asof" @submit.prevent="viewAsOf"><label class="zj-field">{{ t('mortgage.asOf') }}<input v-model="asOf" type="date"></label><button class="zj-btn" type="submit">{{ t('mortgage.show') }}</button></form>
            <div class="zj-grid cols-3">
                <div class="zj-stat"><div class="zj-stat-l">{{ t('mortgage.principalOutstanding') }}</div><div class="zj-stat-v zj-num">{{ money(statement.principal_outstanding) }}</div></div>
                <div class="zj-stat"><div class="zj-stat-l">{{ t('mortgage.interestDue') }}</div><div class="zj-stat-v zj-num">{{ money(statement.interest_due) }}</div></div>
                <div class="zj-stat"><div class="zj-stat-l">{{ t('mortgage.payable') }}</div><div class="zj-stat-v zj-num">{{ money(statement.total_payable_to_redeem) }}</div></div>
            </div>
            <dl class="mg-dl">
                <dt>{{ t('mortgage.asOf') }}</dt><dd class="zj-num">{{ plain(statement.as_of) }}</dd>
                <dt>{{ t('mortgage.start') }}</dt><dd class="zj-num">{{ plain(statement.start_date) }}</dd>
                <dt>{{ t('mortgage.maturity') }}</dt><dd class="zj-num">{{ plain(statement.maturity_date) }}</dd>
                <dt>{{ t('mortgage.principal') }}</dt><dd class="zj-num">{{ money(statement.original_principal) }}</dd>
                <dt>{{ t('mortgage.principalPaid') }}</dt><dd class="zj-num">{{ money(statement.principal_paid) }}</dd>
                <dt>{{ t('mortgage.interestAccrued') }}</dt><dd class="zj-num">{{ money(statement.interest_accrued) }}</dd>
                <dt>{{ t('mortgage.interestPaid') }}</dt><dd class="zj-num">{{ money(statement.interest_paid) }}</dd>
                <dt>{{ t('mortgage.minimumCharge') }}</dt><dd class="zj-num">{{ money(statement.minimum_charge_adjustment) }}</dd>
                <dt>{{ t('mortgage.daysElapsed') }}</dt><dd class="zj-num">{{ plain(String(statement.days_elapsed)) }}</dd>
                <dt>{{ t('mortgage.daysToMaturity') }}</dt><dd class="zj-num">{{ plain(String(statement.days_to_maturity)) }}</dd>
                <dt>{{ t('mortgage.method') }}</dt><dd>{{ t(`mortgage.method.${mortgage.policy.method}`) }} · <span class="zj-num">{{ rateText(mortgage.policy) }}</span> · {{ t(`mortgage.dayCount.${mortgage.policy.day_count}`) }} · {{ t(`mortgage.allocation.${mortgage.policy.allocation}`) }}</dd>
            </dl>
        </section>

        <section v-if="!statementOnly && (can.manage || can.redeem || can.cancel)" class="zj-card zj-card-b">
            <div class="zj-actions mg-actions">
                <button v-if="can.manage" type="button" class="zj-btn zj-btn--primary" @click="toggle('pay')">{{ t('mortgage.pay') }}</button>
                <button v-if="can.redeem" type="button" class="zj-btn zj-btn--primary" @click="toggle('redeem')">{{ t('mortgage.redeem') }}</button>
                <button v-if="can.redeem" type="button" class="zj-btn" @click="toggle('renew')">{{ t('mortgage.renew') }}</button>
                <button v-if="can.manage" type="button" class="zj-btn" @click="toggle('increase')">{{ t('mortgage.increase') }}</button>
                <button v-if="can.manage" type="button" class="zj-btn" @click="toggle('accrue')">{{ t('mortgage.accrue') }}</button>
                <button v-if="can.manage" type="button" class="zj-btn" @click="toggle('forfeit')">{{ t('mortgage.forfeit') }}</button>
                <button v-if="can.cancel" type="button" class="zj-btn" @click="toggle('cancel')">{{ t('mortgage.cancel') }}</button>
            </div>

            <form v-if="open === 'pay'" class="mg-sheet" @submit.prevent="send(pay, 'pay')">
                <label class="zj-field">{{ t('mortgage.date') }}<input v-model="pay.date" type="date" :max="today"><span v-if="pay.errors.date" class="zj-err">{{ pay.errors.date }}</span></label>
                <label class="zj-field">{{ t('mortgage.amount') }}<input :value="pay.amount" inputmode="decimal" @input="amountInput(pay, $event)"><span v-if="pay.errors.amount" class="zj-err">{{ pay.errors.amount }}</span></label>
                <label class="zj-field">{{ t('mortgage.disbursedVia') }}<select v-model="pay.method"><option v-for="m in methods" :key="m" :value="m">{{ t(`mortgage.methodPay.${m}`) }}</option></select></label>
                <label class="zj-field">{{ t('mortgage.allocation') }}<select v-model="pay.allocation"><option value="">{{ t('mortgage.allocationPolicy') }}</option><option v-for="a in ['interest_first', 'principal_first']" :key="a" :value="a">{{ t(`mortgage.allocation.${a}`) }}</option></select></label>
                <label class="zj-field">{{ t('mortgage.reference') }}<input v-model="pay.reference" maxlength="120"></label>
                <span v-if="pay.errors.mortgage" class="zj-err">{{ pay.errors.mortgage }}</span>
                <button class="zj-btn zj-btn--primary" type="submit" :disabled="pay.processing">{{ t('mortgage.submit') }}</button>
            </form>

            <form v-if="open === 'redeem'" class="mg-sheet" @submit.prevent="send(redeem, 'redeem')">
                <p class="zj-hint">{{ t('mortgage.redeemHelp') }}</p>
                <label class="zj-field">{{ t('mortgage.date') }}<input v-model="redeem.date" type="date" :max="today"><span v-if="redeem.errors.date" class="zj-err">{{ redeem.errors.date }}</span></label>
                <label class="zj-field">{{ t('mortgage.amount') }}<input :value="redeem.amount" inputmode="decimal" @input="amountInput(redeem, $event)"><span v-if="redeem.errors.amount" class="zj-err">{{ redeem.errors.amount }}</span></label>
                <label class="zj-field">{{ t('mortgage.disbursedVia') }}<select v-model="redeem.method"><option v-for="m in methods" :key="m" :value="m">{{ t(`mortgage.methodPay.${m}`) }}</option></select></label>
                <label class="zj-field">{{ t('mortgage.reference') }}<input v-model="redeem.reference" maxlength="120"></label>
                <button class="zj-btn zj-btn--primary" type="submit" :disabled="redeem.processing">{{ t('mortgage.submit') }}</button>
            </form>

            <form v-if="open === 'renew'" class="mg-sheet" @submit.prevent="send(renew, 'renew')">
                <label class="zj-field">{{ t('mortgage.renew') }}<select v-model="renew.kind"><option value="extension">{{ t('mortgage.kind.extension') }}</option><option value="renewal">{{ t('mortgage.kind.renewal') }}</option></select></label>
                <label class="zj-field">{{ t('mortgage.date') }}<input v-model="renew.date" type="date" :max="today"><span v-if="renew.errors.date" class="zj-err">{{ renew.errors.date }}</span></label>
                <label class="zj-field">{{ t('mortgage.newMaturity') }}<input v-model="renew.new_maturity" type="date"><span v-if="renew.errors.new_maturity" class="zj-err">{{ renew.errors.new_maturity }}</span></label>
                <label v-if="renew.kind === 'renewal'" class="zj-check"><input v-model="renew.interest_settled" type="checkbox"> {{ t('mortgage.interestSettled') }}</label>
                <button class="zj-btn zj-btn--primary" type="submit" :disabled="renew.processing">{{ t('mortgage.submit') }}</button>
            </form>

            <form v-if="open === 'increase'" class="mg-sheet" @submit.prevent="send(increase, 'increase')">
                <label class="zj-field">{{ t('mortgage.date') }}<input v-model="increase.date" type="date" :max="today"><span v-if="increase.errors.date" class="zj-err">{{ increase.errors.date }}</span></label>
                <label class="zj-field">{{ t('mortgage.amount') }}<input :value="increase.amount" inputmode="decimal" @input="amountInput(increase, $event)"><span v-if="increase.errors.amount" class="zj-err">{{ increase.errors.amount }}</span></label>
                <label class="zj-field">{{ t('mortgage.disbursedVia') }}<select v-model="increase.method"><option v-for="m in methods" :key="m" :value="m">{{ t(`mortgage.methodPay.${m}`) }}</option></select></label>
                <button class="zj-btn zj-btn--primary" type="submit" :disabled="increase.processing">{{ t('mortgage.submit') }}</button>
            </form>

            <form v-if="open === 'accrue'" class="mg-sheet" @submit.prevent="accrue.post(route('app.mortgages.accrue', mortgage.id), { preserveScroll: true, onSuccess: () => { open = ''; } })">
                <label class="zj-field">{{ t('mortgage.asOf') }}<input v-model="accrue.date" type="date" :max="today"><span v-if="accrue.errors.date" class="zj-err">{{ accrue.errors.date }}</span></label>
                <button class="zj-btn zj-btn--primary" type="submit" :disabled="accrue.processing">{{ t('mortgage.submit') }}</button>
            </form>

            <form v-if="open === 'forfeit'" class="mg-sheet" @submit.prevent="doForfeit">
                <p class="zj-alert is-warn">{{ t('mortgage.forfeitHelp') }}</p>
                <label class="zj-field">{{ t('mortgage.date') }}<input v-model="forfeit.date" type="date" :max="today"><span v-if="forfeit.errors.date" class="zj-err">{{ forfeit.errors.date }}</span></label>
                <label class="zj-field">{{ t('mortgage.reason') }}<input v-model="forfeit.reason" maxlength="500"><span v-if="forfeit.errors.reason" class="zj-err">{{ forfeit.errors.reason }}</span></label>
                <button class="zj-btn zj-btn--primary" type="submit" :disabled="forfeit.processing">{{ t('mortgage.forfeit') }}</button>
            </form>

            <form v-if="open === 'cancel'" class="mg-sheet" @submit.prevent="doCancel">
                <label class="zj-field">{{ t('mortgage.reason') }}<input v-model="cancel.reason" maxlength="500"><span v-if="cancel.errors.reason" class="zj-err">{{ cancel.errors.reason }}</span></label>
                <button class="zj-btn zj-btn--primary" type="submit" :disabled="cancel.processing">{{ t('mortgage.cancel') }}</button>
            </form>
        </section>

        <section v-if="schedule.length" class="zj-card">
            <div class="zj-card-h">{{ t('mortgage.schedule') }}</div>
            <p class="zj-hint zj-card-b">{{ t('mortgage.scheduleHelp') }}</p>
            <div class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('mortgage.dueDate') }}</th><th class="r">{{ t('mortgage.days') }}</th><th class="r">{{ t('mortgage.expected') }}</th><th class="r">{{ t('mortgage.cumulative') }}</th></tr></thead>
                <tbody><tr v-for="r in schedule" :key="r.due_date">
                    <td class="zj-num">{{ plain(r.due_date) }}<span v-if="r.is_maturity" class="zj-badge">{{ t('mortgage.maturity') }}</span></td>
                    <td class="r zj-num">{{ plain(String(r.days)) }}</td><td class="r zj-num">{{ money(r.expected_interest) }}</td><td class="r zj-num">{{ money(r.cumulative_interest) }}</td>
                </tr></tbody>
            </table></div>
        </section>

        <section class="zj-card">
            <div class="zj-card-h">{{ t('mortgage.items') }} · {{ t('mortgage.totalFine') }} <WeightText :weight="mortgage.total_fine" compact /></div>
            <div class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('mortgage.description') }}</th><th>{{ t('mortgage.gross') }}</th><th>{{ t('mortgage.net') }}</th><th>{{ t('mortgage.fine') }}</th><th class="r">{{ t('mortgage.appraised') }}</th></tr></thead>
                <tbody><tr v-for="it in mortgage.items" :key="it.id">
                    <td>{{ it.description }} <span class="zj-muted">{{ it.purity_code }}</span><a v-if="it.photo_url" :href="it.photo_url" target="_blank" rel="noopener" class="zj-btn zj-btn--sm">{{ t('mortgage.photo') }}</a></td>
                    <td><WeightText :weight="it.gross" /></td><td><WeightText :weight="it.net" /></td><td><WeightText :weight="it.fine" compact /></td>
                    <td class="r zj-num">{{ money(it.appraised_value) }}</td>
                </tr></tbody>
            </table></div>
        </section>

        <section class="zj-card">
            <div class="zj-card-h">{{ t('mortgage.history') }}</div>
            <div class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('mortgage.date') }}</th><th></th><th class="r">{{ t('mortgage.amount') }}</th><th class="r">{{ t('mortgage.interestPaid') }}</th><th class="r">{{ t('mortgage.principalPaid') }}</th><th>{{ t('mortgage.journal') }}</th><th>{{ t('mortgage.by') }}</th></tr></thead>
                <tbody><tr v-for="e in mortgage.events" :key="e.id">
                    <td class="zj-num">{{ plain(e.date) }}</td>
                    <td>{{ t(`mortgage.event.${e.type}`) }}<span v-if="e.new_maturity" class="zj-num"> → {{ plain(e.new_maturity) }}</span><span v-if="e.method"> · {{ t(`mortgage.methodPay.${e.method}`) }}</span><span v-if="e.note" class="zj-muted"> · {{ e.note }}</span></td>
                    <td class="r zj-num">{{ money(e.amount) }}</td><td class="r zj-num">{{ money(e.interest_part) }}</td><td class="r zj-num">{{ money(e.principal_part) }}</td>
                    <td class="zj-num">{{ e.journal_number ? '#' + plain(String(e.journal_number)) : '' }}</td><td>{{ e.by || '' }}</td>
                </tr></tbody>
            </table></div>
        </section>
    </AppLayout>
</template>

<style scoped>
.mg-asof { display: flex; gap: 12px; align-items: flex-end; margin-bottom: 12px; }
.mg-dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; margin-top: 12px; }
.mg-dl dt { color: var(--zj-muted, #666); }
.mg-dl dd { margin: 0; }
.mg-actions { flex-wrap: wrap; }
.mg-sheet { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; align-items: end; margin-top: 16px; }
.zj-card { margin-bottom: 16px; }
</style>
