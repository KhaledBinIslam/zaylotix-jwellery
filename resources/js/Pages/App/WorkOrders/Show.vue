<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightInput from '@/Components/ui/WeightInput.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { confirmAsync } from '@/composables/useConfirm';
import { cleanNumberInput, formatMoney, formatPlain } from '@/support/format';

/**
 * One work order: gold issued / received / still with the karigar (per purity), wastage against the allowed limit,
 * wages earned / paid / owed, history, and the action sheets. Every number is the server's; the browser computes nothing.
 */
const props = defineProps({
    order: Object, position: Object, karigarGold: Array, today: String, purities: Array, categories: Array, methods: Array, can: Object,
});
const { t, lang } = useI18n();
useFlashToast();
const money = (v) => (v === null || v === undefined ? '—' : formatMoney(v, { scale: 2, lang: lang.value }));
const plain = (v) => formatPlain(v ?? '', { lang: lang.value });
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`);
const purityLabel = (p) => (lang.value === 'en' ? p.label_en : p.label_bn) || p.code;
// purities issued on this order: a piece may be made from one of them at a lower karat (alloy added)
const issuedPurities = computed(() => (props.purities || []).filter((p) => (props.position?.purities || []).some((r) => r.purity === p.code)));
const catLabel = (c) => (lang.value === 'en' ? c.name_en : c.name_bn);

const open = ref('');
const toggle = (name) => { open.value = open.value === name ? '' : name; };
const blankLine = () => ({ kind: 'finished', purity_id: '', gross: { mode: 'gram', gram: '' }, stone: { mode: 'gram', gram: '' }, description: '', to_stock: false, category_id: '', name_bn: '', source_purity_id: '' });

const issue = useForm({ client_uuid: newUuid(), date: props.today, purity_id: '', weight: { mode: 'gram', gram: '' }, note: '' });
const receive = useForm({ client_uuid: newUuid(), date: props.today, lines: [blankLine()] });
const pay = useForm({ client_uuid: newUuid(), date: props.today, amount: '', method: 'cash', reference: '' });
const complete = useForm({ date: props.today, accept_over_limit: false });
const cancel = useForm({ reason: '' });

const send = (form, name) => form.post(route(`app.workOrders.${name}`, props.order.id), {
    preserveScroll: true,
    onSuccess: () => { open.value = ''; form.reset(); if ('client_uuid' in form) form.client_uuid = newUuid(); },
});
async function doComplete() {
    if (!(await confirmAsync(t('wo.completeConfirm', { number: props.order.number })))) return;
    send(complete, 'complete');
}
async function doCancel() {
    if (!(await confirmAsync(t('wo.cancelConfirm', { number: props.order.number })))) return;
    send(cancel, 'cancel');
}
const err = (form, key) => form.errors[key] || '';
</script>

<template>
    <Head :title="t('wo.title') + ' ' + order.number" />
    <AppLayout :title="t('wo.title')">
        <div class="zj-pagehead">
            <div>
                <h1><span class="zj-num">{{ order.number }}</span> <span class="zj-badge">{{ t(`wo.status.${order.status}`) }}</span>
                    <span v-if="position.over_limit" class="zj-badge is-warn">{{ t('wo.overLimit') }}</span></h1>
                <p><Link v-if="order.party" :href="route('app.karigars.show', order.party.id)">{{ order.party.name }}</Link><span v-if="order.party && order.party.phone" class="zj-num"> · {{ order.party.phone }}</span> · {{ order.branch }}</p>
            </div>
            <div class="zj-actions">
                <Link :href="route('app.workOrders.index')" class="zj-btn">{{ t('wo.back') }}</Link>
                <a :href="route('app.workOrders.print', order.id)" class="zj-btn">{{ t('wo.print') }}</a>
            </div>
        </div>

        <p v-if="can.otherBranch" class="zj-alert">{{ t('wo.otherBranch') }}</p>
        <p v-if="order.closed_on" class="zj-alert">{{ t('wo.closed', { date: plain(order.closed_on), status: t(`wo.status.${order.status}`), name: order.closed_by || '—' }) }}<span v-if="order.close_reason"> — {{ order.close_reason }}</span></p>

        <section class="zj-card zj-card-b">
            <div class="wo-facts">
                <div><span class="zj-muted">{{ t('wo.description') }}</span><b>{{ order.description }}</b></div>
                <div v-if="order.design"><span class="zj-muted">{{ t('wo.design') }}</span><b>{{ order.design }}</b></div>
                <div><span class="zj-muted">{{ t('wo.orderDate') }}</span><b class="zj-num">{{ plain(order.order_date) }}</b></div>
                <div v-if="order.expected_return_date"><span class="zj-muted">{{ t('wo.expected') }}</span><b class="zj-num">{{ plain(order.expected_return_date) }}</b></div>
                <div><span class="zj-muted">{{ t('wo.wage') }}</span><b class="zj-num">{{ t(`wo.wageType.${order.wage_type}`) }} · {{ money(order.wage_value) }}</b></div>
                <div><span class="zj-muted">{{ t('wo.allowedWastage') }}</span><b class="zj-num">{{ plain(order.allowed_wastage_percent) }}%</b></div>
            </div>
        </section>

        <div class="wo-cards">
            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ t('wo.goldPosition') }}</div>
                <p v-if="!position.purities.length" class="zj-muted">{{ t('wo.none') }}</p>
                <table v-else class="zj-table">
                    <thead><tr><th>{{ t('karigar.purity') }}</th><th class="r">{{ t('wo.issued') }}</th><th class="r">{{ t('wo.received') }}</th><th class="r">{{ t('wo.remaining') }}</th></tr></thead>
                    <tbody><tr v-for="p in position.purities" :key="p.purity">
                        <td>{{ p.purity }}</td><td class="r"><WeightText :weight="p.issued" /></td><td class="r"><WeightText :weight="p.received" /></td><td class="r"><WeightText :weight="p.remaining" /></td>
                    </tr></tbody>
                </table>
                <p class="wo-line"><span>{{ t('wo.finished') }}</span><span><WeightText :weight="position.finished_weight" compact /> · {{ plain(String(position.finished_pieces)) }} {{ t('wo.pieces') }}</span></p>
            </section>

            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ position.wastage_final ? t('wo.wastageFinal') : t('wo.wastageProjected') }}</div>
                <p class="wo-big"><WeightText :weight="position.wastage_fine" /></p>
                <p v-if="position.wastage_percent !== null" :class="['zj-badge', position.over_limit ? 'is-warn' : '']">
                    {{ t('wo.wastageVsLimit', { percent: plain(position.wastage_percent), allowed: plain(position.allowed_percent) }) }} · {{ position.over_limit ? t('wo.overLimit') : t('wo.withinLimit') }}</p>
            </section>

            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ t('wo.wages') }}</div>
                <p class="wo-line"><span>{{ t('wo.wageAccrued') }}</span><b class="zj-num">{{ money(position.wage_accrued) }}</b></p>
                <p class="wo-line"><span>{{ t('wo.wagePaid') }}</span><b class="zj-num">{{ money(position.wage_paid) }}</b></p>
                <p class="wo-line"><span>{{ t('wo.wageDue') }}</span><b class="zj-num">{{ money(position.wage_due) }}</b></p>
            </section>

            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ t('wo.karigarGoldAll') }}</div>
                <p v-if="!karigarGold.length" class="zj-muted">{{ t('karigar.noGold') }}</p>
                <p v-for="g in karigarGold" :key="g.purity" class="wo-line"><span>{{ g.purity }}</span><WeightText :weight="g.fine" compact /></p>
            </section>
        </div>

        <div v-if="can.gold || can.manage || can.pay" class="zj-actions wo-actions">
            <button v-if="can.gold" type="button" class="zj-btn" @click="toggle('issue')">{{ t('wo.issueGold') }}</button>
            <button v-if="can.gold" type="button" class="zj-btn" @click="toggle('receive')">{{ t('wo.receiveGold') }}</button>
            <button v-if="can.pay" type="button" class="zj-btn" @click="toggle('pay')">{{ t('wo.payWage') }}</button>
            <button v-if="can.manage" type="button" class="zj-btn zj-btn--primary" @click="toggle('complete')">{{ t('wo.complete') }}</button>
            <button v-if="can.cancel" type="button" class="zj-btn" @click="toggle('cancel')">{{ t('wo.cancel') }}</button>
        </div>

        <form v-if="open === 'issue'" class="zj-card zj-card-b" @submit.prevent="send(issue, 'issue')">
            <div class="zj-card-h">{{ t('wo.issueGold') }}</div>
            <p class="zj-hint">{{ t('wo.issueHelp') }}</p>
            <div class="wo-grid">
                <label class="zj-field">{{ t('wo.date') }}<input v-model="issue.date" type="date" :max="today"><span v-if="err(issue, 'date')" class="zj-err">{{ err(issue, 'date') }}</span></label>
                <label class="zj-field">{{ t('karigar.purity') }}<select v-model="issue.purity_id"><option value="">{{ t('wo.choose') }}</option><option v-for="p in purities" :key="p.id" :value="p.id">{{ purityLabel(p) }}</option></select>
                    <span v-if="err(issue, 'purity_id')" class="zj-err">{{ err(issue, 'purity_id') }}</span></label>
                <WeightInput v-model="issue.weight" :label="t('karigar.weight')" :error="err(issue, 'weight')" />
                <label class="zj-field">{{ t('wo.note') }}<input v-model="issue.note" maxlength="255"></label>
            </div>
            <div v-if="err(issue, 'work_order')" class="zj-err">{{ err(issue, 'work_order') }}</div>
            <button type="submit" class="zj-btn zj-btn--primary" :disabled="issue.processing">{{ t('wo.submit') }}</button>
        </form>

        <form v-if="open === 'receive'" class="zj-card zj-card-b" @submit.prevent="send(receive, 'receive')">
            <div class="zj-card-h">{{ t('wo.receiveGold') }}</div>
            <p class="zj-hint">{{ t('wo.receiveHelp') }}</p>
            <label class="zj-field">{{ t('wo.date') }}<input v-model="receive.date" type="date" :max="today"><span v-if="err(receive, 'date')" class="zj-err">{{ err(receive, 'date') }}</span></label>
            <div v-if="err(receive, 'lines')" class="zj-err">{{ err(receive, 'lines') }}</div>
            <div v-for="(ln, i) in receive.lines" :key="i" class="wo-item">
                <div class="wo-grid">
                    <label class="zj-field">{{ t('wo.kind') }}<select v-model="ln.kind"><option v-for="k in ['finished', 'scrap', 'returned_gold']" :key="k" :value="k">{{ t(`wo.kind.${k}`) }}</option></select></label>
                    <label class="zj-field">{{ t('karigar.purity') }}<select v-model="ln.purity_id"><option value="">{{ t('wo.choose') }}</option><option v-for="p in purities" :key="p.id" :value="p.id">{{ purityLabel(p) }}</option></select>
                        <span v-if="err(receive, `lines.${i}.purity_id`)" class="zj-err">{{ err(receive, `lines.${i}.purity_id`) }}</span></label>
                    <label class="zj-field">{{ t('wo.madeFrom') }}<select v-model="ln.source_purity_id"><option value="">{{ t('wo.madeFromAuto') }}</option><option v-for="p in issuedPurities" :key="p.id" :value="p.id">{{ purityLabel(p) }}</option></select>
                        <span v-if="err(receive, `lines.${i}.source_purity_id`)" class="zj-err">{{ err(receive, `lines.${i}.source_purity_id`) }}</span></label>
                    <WeightInput v-model="ln.gross" :label="ln.kind === 'finished' ? t('wo.gross') : t('karigar.weight')" :error="err(receive, `lines.${i}.gross`)" />
                    <WeightInput v-if="ln.kind === 'finished'" v-model="ln.stone" :label="t('wo.stone')" :error="err(receive, `lines.${i}.stone`)" />
                    <label class="zj-field">{{ t('wo.description') }}<input v-model="ln.description" maxlength="255"></label>
                    <label v-if="ln.kind === 'finished'" class="wo-check"><input v-model="ln.to_stock" type="checkbox"> {{ t('wo.toStock') }}</label>
                    <label v-if="ln.kind === 'finished' && ln.to_stock" class="zj-field">{{ t('wo.category') }}<select v-model="ln.category_id"><option value="">{{ t('wo.choose') }}</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ catLabel(c) }}</option></select>
                        <span v-if="err(receive, `lines.${i}.category_id`)" class="zj-err">{{ err(receive, `lines.${i}.category_id`) }}</span></label>
                    <label v-if="ln.kind === 'finished' && ln.to_stock" class="zj-field">{{ t('wo.itemName') }}<input v-model="ln.name_bn" maxlength="255"></label>
                </div>
                <button v-if="receive.lines.length > 1" type="button" class="zj-btn zj-btn--sm" @click="receive.lines.splice(i, 1)">{{ t('wo.removeLine') }}</button>
            </div>
            <div v-if="err(receive, 'work_order')" class="zj-err">{{ err(receive, 'work_order') }}</div>
            <div class="zj-actions">
                <button type="button" class="zj-btn" @click="receive.lines.push(blankLine())">{{ t('wo.addLine') }}</button>
                <button type="submit" class="zj-btn zj-btn--primary" :disabled="receive.processing">{{ t('wo.submit') }}</button>
            </div>
        </form>

        <form v-if="open === 'pay'" class="zj-card zj-card-b" @submit.prevent="send(pay, 'pay')">
            <div class="zj-card-h">{{ t('wo.payWage') }} · {{ t('wo.wageDue') }} {{ money(position.wage_due) }}</div>
            <div class="wo-grid">
                <label class="zj-field">{{ t('wo.date') }}<input v-model="pay.date" type="date" :max="today"><span v-if="err(pay, 'date')" class="zj-err">{{ err(pay, 'date') }}</span></label>
                <label class="zj-field">{{ t('wo.amount') }}<input :value="pay.amount" inputmode="decimal" @input="pay.amount = cleanNumberInput($event.target.value)"><span v-if="err(pay, 'amount')" class="zj-err">{{ err(pay, 'amount') }}</span></label>
                <label class="zj-field">{{ t('wo.method') }}<select v-model="pay.method"><option v-for="m in methods" :key="m" :value="m">{{ t(`wo.method.${m}`) }}</option></select></label>
                <label class="zj-field">{{ t('wo.reference') }}<input v-model="pay.reference" maxlength="120"></label>
            </div>
            <div v-if="err(pay, 'work_order')" class="zj-err">{{ err(pay, 'work_order') }}</div>
            <button type="submit" class="zj-btn zj-btn--primary" :disabled="pay.processing">{{ t('wo.submit') }}</button>
        </form>

        <form v-if="open === 'complete'" class="zj-card zj-card-b" @submit.prevent="doComplete">
            <div class="zj-card-h">{{ t('wo.complete') }}</div>
            <p class="zj-hint">{{ t('wo.completeHelp') }}</p>
            <label class="zj-field">{{ t('wo.date') }}<input v-model="complete.date" type="date" :max="today"><span v-if="err(complete, 'date')" class="zj-err">{{ err(complete, 'date') }}</span></label>
            <label v-if="position.over_limit && can.acceptOverLimit" class="wo-check"><input v-model="complete.accept_over_limit" type="checkbox"> {{ t('wo.acceptOverLimit') }}</label>
            <div v-if="err(complete, 'accept_over_limit')" class="zj-err">{{ err(complete, 'accept_over_limit') }}</div>
            <div v-if="err(complete, 'work_order')" class="zj-err">{{ err(complete, 'work_order') }}</div>
            <button type="submit" class="zj-btn zj-btn--primary" :disabled="complete.processing">{{ t('wo.submit') }}</button>
        </form>

        <form v-if="open === 'cancel'" class="zj-card zj-card-b" @submit.prevent="doCancel">
            <div class="zj-card-h">{{ t('wo.cancel') }}</div>
            <label class="zj-field">{{ t('wo.reason') }}<input v-model="cancel.reason" maxlength="500"><span v-if="err(cancel, 'reason')" class="zj-err">{{ err(cancel, 'reason') }}</span></label>
            <div v-if="err(cancel, 'work_order')" class="zj-err">{{ err(cancel, 'work_order') }}</div>
            <button type="submit" class="zj-btn" :disabled="cancel.processing">{{ t('wo.submit') }}</button>
        </form>

        <section class="zj-card zj-tablewrap">
            <div class="zj-card-h">{{ t('wo.issues') }}</div>
            <p v-if="!order.issues.length" class="zj-empty">{{ t('wo.none') }}</p>
            <table v-else class="zj-table">
                <thead><tr><th>{{ t('wo.date') }}</th><th>{{ t('karigar.purity') }}</th><th class="r">{{ t('karigar.weight') }}</th><th class="r">{{ t('karigar.fine') }}</th><th>{{ t('wo.note') }}</th><th>{{ t('wo.by') }}</th><th>{{ t('wo.journal') }}</th></tr></thead>
                <tbody><tr v-for="i in order.issues" :key="i.id">
                    <td class="zj-num">{{ plain(i.date) }}</td><td>{{ i.purity }}</td><td class="r"><WeightText :weight="i.weight" /></td><td class="r"><WeightText :weight="i.fine" compact /></td>
                    <td>{{ i.note || '' }}</td><td>{{ i.by || '' }}</td><td class="zj-num">{{ i.journal_number || '' }}</td>
                </tr></tbody>
            </table>
        </section>

        <section class="zj-card zj-tablewrap">
            <div class="zj-card-h">{{ t('wo.receipts') }}</div>
            <p v-if="!order.receipts.length" class="zj-empty">{{ t('wo.none') }}</p>
            <table v-else class="zj-table">
                <thead><tr><th>{{ t('wo.date') }}</th><th>{{ t('wo.kind') }}</th><th>{{ t('karigar.purity') }}</th><th class="r">{{ t('karigar.weight') }}</th><th class="r">{{ t('karigar.fine') }}</th><th>{{ t('wo.itemTag') }}</th><th>{{ t('wo.by') }}</th><th>{{ t('wo.journal') }}</th></tr></thead>
                <tbody><tr v-for="r in order.receipts" :key="r.id">
                    <td class="zj-num">{{ plain(r.date) }}</td><td>{{ t(`wo.kind.${r.kind}`) }}<span v-if="r.description" class="zj-muted"> · {{ r.description }}</span></td><td>{{ r.purity }}<span v-if="r.source_purity" class="zj-muted" style="display:block">{{ t('wo.fromPurity', { purity: r.source_purity }) }} <WeightText :weight="r.source_weight" compact /></span></td>
                    <td class="r"><WeightText :weight="r.weight" /></td><td class="r"><WeightText :weight="r.fine" compact /></td>
                    <td class="zj-num">{{ r.item_tag || '' }}</td><td>{{ r.by || '' }}</td><td class="zj-num">{{ r.journal_number || '' }}</td>
                </tr></tbody>
            </table>
        </section>

        <section class="zj-card zj-tablewrap">
            <div class="zj-card-h">{{ t('wo.wages') }}</div>
            <p v-if="!order.wages.length" class="zj-empty">{{ t('wo.none') }}</p>
            <table v-else class="zj-table">
                <thead><tr><th>{{ t('wo.date') }}</th><th>{{ t('wo.kind') }}</th><th class="r">{{ t('wo.amount') }}</th><th>{{ t('wo.method') }}</th><th>{{ t('wo.by') }}</th><th>{{ t('wo.journal') }}</th></tr></thead>
                <tbody><tr v-for="w in order.wages" :key="w.id">
                    <td class="zj-num">{{ plain(w.date) }}</td><td>{{ t(`wo.wageKind.${w.kind}`) }}<span v-if="w.basis" class="zj-muted zj-num"> · {{ w.basis }}</span></td>
                    <td class="r zj-num">{{ money(w.amount) }}</td><td>{{ w.method ? t(`wo.method.${w.method}`) : '' }}<span v-if="w.reference" class="zj-muted"> · {{ w.reference }}</span></td>
                    <td>{{ w.by || '' }}</td><td class="zj-num">{{ w.journal_number || '' }}</td>
                </tr></tbody>
            </table>
        </section>
    </AppLayout>
</template>

<style scoped>
.wo-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; }
.wo-facts > div { display: flex; flex-direction: column; gap: 2px; }
.wo-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px; margin: 16px 0; }
.wo-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin-bottom: 12px; }
.wo-item { border-top: 1px solid var(--zj-line, #ddd); padding: 12px 0; }
.wo-line { display: flex; justify-content: space-between; gap: 8px; margin: 6px 0; }
.wo-big { font-size: 22px; margin: 8px 0; }
.wo-check { display: flex; gap: 6px; align-items: center; }
.wo-actions { margin-bottom: 16px; flex-wrap: wrap; }
.zj-card { margin-bottom: 16px; }
</style>
