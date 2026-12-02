<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { confirmAsync } from '@/composables/useConfirm';
import { cleanNumberInput, formatMoney, formatPlain } from '@/support/format';

/**
 * One custom order: what was ordered, the estimate snapshot, the advance received / held / applied / refunded, and the
 * actions (advance, ready, deliver through the POS invoice, cancel with refund). Every number is the server's.
 */
const props = defineProps({
    order: Object, advance: Object, customerAdvance: String, today: String, methods: Array, saleMethods: Array, can: Object,
});
const { t, lang } = useI18n();
useFlashToast();
const money = (v) => (v === null || v === undefined ? '—' : formatMoney(v, { scale: 2, lang: lang.value }));
const plain = (v) => formatPlain(v ?? '', { lang: lang.value });
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`);

const open = ref('');
const toggle = (name) => { open.value = open.value === name ? '' : name; };

const adv = useForm({ client_uuid: newUuid(), date: props.today, amount: '', method: 'cash', reference: '' });
const ready = useForm({ date: props.today });
const cancel = useForm({ reason: '', refund_method: '', reference: '' });
const deliver = useForm({ client_uuid: newUuid(), items: [], payments: [] });
const pieces = ref([]);
const tag = ref('');
const notice = ref('');

const send = (form, name, transform) => (transform ? form.transform(transform) : form).post(route(`app.orders.${name}`, props.order.id), {
    preserveScroll: true,
    onSuccess: () => { open.value = ''; form.reset(); if ('client_uuid' in form) form.client_uuid = newUuid(); },
});
async function doReady() {
    if (!(await confirmAsync(t('co.readyConfirm', { number: props.order.number })))) return;
    send(ready, 'ready');
}
async function doCancel() {
    if (!(await confirmAsync(t('co.cancelConfirm', { number: props.order.number })))) return;
    send(cancel, 'cancel');
}
async function findPiece() {
    const q = tag.value.trim();
    notice.value = '';
    if (!q) return;
    try {
        const { data } = await window.axios.get(route('app.pos.lookup'), { params: { q } });
        const hit = data.exact && data.items.length === 1 ? data.items[0] : null;
        if (!hit) { notice.value = t('co.notFound'); return; }
        if (!pieces.value.some((p) => p.id === hit.id)) pieces.value.push(hit);
        tag.value = '';
    } catch { notice.value = t('co.notFound'); }
}
async function doDeliver() {
    if (!(await confirmAsync(t('co.deliverConfirm', { number: props.order.number })))) return;
    send(deliver, 'deliver', (d) => ({ ...d, items: pieces.value.map((p) => ({ item_id: p.id })), payments: d.payments.filter((p) => p.amount !== '') }));
}
const err = (form, key) => form.errors[key] || '';
const deliverErrors = () => Object.entries(deliver.errors).filter(([k]) => k !== 'client_uuid').map(([, v]) => v);
</script>

<template>
    <Head :title="t('co.title') + ' ' + order.number" />
    <AppLayout :title="t('co.title')">
        <div class="zj-pagehead">
            <div>
                <h1><span class="zj-num">{{ order.number }}</span> <span class="zj-badge">{{ t(`co.status.${order.status}`) }}</span></h1>
                <p><span v-if="order.party">{{ order.party.name }}</span><span v-if="order.party && order.party.phone" class="zj-num"> · {{ order.party.phone }}</span> · {{ order.branch }}</p>
            </div>
            <div class="zj-actions">
                <Link :href="route('app.orders.index')" class="zj-btn">{{ t('co.back') }}</Link>
                <a :href="route('app.orders.print', order.id)" class="zj-btn">{{ t('co.print') }}</a>
            </div>
        </div>

        <p v-if="can.otherBranch" class="zj-alert">{{ t('co.otherBranch') }}</p>
        <p v-if="order.ready_on" class="zj-alert">{{ t('co.readyOn', { date: plain(order.ready_on), name: order.ready_by || '—' }) }}</p>
        <p v-if="order.delivered_on" class="zj-alert">{{ t('co.deliveredOn', { date: plain(order.delivered_on), name: order.delivered_by || '—' }) }}
            <span v-if="order.invoice"> · {{ t('co.invoice') }} <Link :href="route('app.invoices.show', order.invoice.id)" class="zj-num">{{ order.invoice.number }}</Link> · {{ money(order.invoice.grand_total) }}</span></p>
        <p v-if="order.closed_on" class="zj-alert">{{ t('co.cancelledOn', { date: plain(order.closed_on), name: order.closed_by || '—' }) }}<span v-if="order.close_reason"> — {{ order.close_reason }}</span></p>

        <section class="zj-card zj-card-b">
            <div class="co-facts">
                <div><span class="zj-muted">{{ t('co.description') }}</span><b>{{ order.description }}</b></div>
                <div v-if="order.design_notes"><span class="zj-muted">{{ t('co.designNotes') }}</span><b>{{ order.design_notes }}</b></div>
                <div><span class="zj-muted">{{ t('co.orderDate') }}</span><b class="zj-num">{{ plain(order.order_date) }}</b></div>
                <div v-if="order.promised_date"><span class="zj-muted">{{ t('co.promisedDate') }}</span><b class="zj-num">{{ plain(order.promised_date) }}</b></div>
                <div v-if="order.purity"><span class="zj-muted">{{ t('co.purity') }}</span><b>{{ order.purity }}</b></div>
                <div v-if="order.weight_min || order.weight_max"><span class="zj-muted">{{ t('co.weightRange') }}</span>
                    <b><WeightText v-if="order.weight_min" :weight="order.weight_min" compact /><span v-if="order.weight_min && order.weight_max"> – </span><WeightText v-if="order.weight_max" :weight="order.weight_max" compact /></b></div>
                <div><span class="zj-muted">{{ t('co.estimate') }}</span>
                    <b v-if="order.estimate_min || order.estimate_max" class="zj-num">{{ order.estimate_min ? money(order.estimate_min) : '' }}<span v-if="order.estimate_min && order.estimate_max"> – </span>{{ order.estimate_max ? money(order.estimate_max) : '' }}
                        <span class="zj-muted"> ({{ t('co.estimateAt', { rate: money(order.rate_per_bhori) }) }})</span></b>
                    <span v-else class="zj-muted">{{ t('co.noEstimate') }}</span></div>
                <div v-if="order.work_order"><span class="zj-muted">{{ t('co.workOrder') }}</span><b class="zj-num">{{ order.work_order.number }}</b></div>
                <div><span class="zj-muted">{{ t('co.createdBy') }}</span><b>{{ order.created_by || '—' }}</b></div>
            </div>
            <div v-if="order.photos.length" class="co-photos">
                <a v-for="n in order.photos" :key="n" :href="route('app.orders.photo', [order.id, n])" target="_blank" rel="noopener"><img :src="route('app.orders.photo', [order.id, n])" :alt="t('co.photo')" loading="lazy"></a>
            </div>
        </section>

        <section class="zj-card zj-card-b">
            <div class="zj-card-h">{{ t('co.advance') }}</div>
            <p class="co-line"><span>{{ t('co.advanceReceived') }}</span><b class="zj-num">{{ money(advance.received) }}</b></p>
            <p v-if="advance.refunded !== '0.00'" class="co-line"><span>{{ t('co.advanceRefunded') }}</span><b class="zj-num">{{ money(advance.refunded) }}</b></p>
            <p v-if="order.status === 'delivered'" class="co-line"><span>{{ t('co.advanceApplied') }}</span><b class="zj-num">{{ money(advance.applied) }}</b></p>
            <p class="co-line"><span>{{ t('co.advanceOutstanding') }}</span><b class="zj-num">{{ money(advance.outstanding) }}</b></p>
            <p v-if="advance.left_with_customer !== '0.00'" class="co-line"><span>{{ t('co.advanceLeft') }}</span><b class="zj-num">{{ money(advance.left_with_customer) }}</b></p>
            <p class="co-line zj-muted"><span>{{ t('co.customerAdvance') }}</span><span class="zj-num">{{ money(customerAdvance) }}</span></p>
            <p v-if="order.invoice && order.invoice.due_total !== '0.00'" class="co-line"><span>{{ t('co.invoiceDue') }}</span><b class="zj-num">{{ money(order.invoice.due_total) }}</b></p>
        </section>

        <div v-if="can.advance || can.ready || can.deliver || can.cancel" class="zj-actions co-actions">
            <button v-if="can.advance" type="button" class="zj-btn" @click="toggle('advance')">{{ t('co.receiveAdvance') }}</button>
            <button v-if="can.ready" type="button" class="zj-btn zj-btn--primary" @click="doReady">{{ t('co.markReady') }}</button>
            <button v-if="can.deliver" type="button" class="zj-btn zj-btn--primary" @click="toggle('deliver')">{{ t('co.deliver') }}</button>
            <button v-if="can.cancel" type="button" class="zj-btn" @click="toggle('cancel')">{{ t('co.cancel') }}</button>
        </div>
        <div v-if="err(ready, 'order') || err(ready, 'date')" class="zj-err">{{ err(ready, 'order') || err(ready, 'date') }}</div>

        <form v-if="open === 'advance'" class="zj-card zj-card-b" @submit.prevent="send(adv, 'advance')">
            <div class="zj-card-h">{{ t('co.receiveAdvance') }}</div>
            <div class="co-grid">
                <label class="zj-field">{{ t('co.date') }}<input v-model="adv.date" type="date" :max="today"><span v-if="err(adv, 'date')" class="zj-err">{{ err(adv, 'date') }}</span></label>
                <label class="zj-field">{{ t('co.amount') }}<input :value="adv.amount" inputmode="decimal" @input="adv.amount = cleanNumberInput($event.target.value)"><span v-if="err(adv, 'amount')" class="zj-err">{{ err(adv, 'amount') }}</span></label>
                <label class="zj-field">{{ t('co.method') }}<select v-model="adv.method"><option v-for="m in methods" :key="m" :value="m">{{ t(`co.method.${m}`) }}</option></select><span v-if="err(adv, 'method')" class="zj-err">{{ err(adv, 'method') }}</span></label>
                <label class="zj-field">{{ t('co.reference') }}<input v-model="adv.reference" maxlength="120"></label>
            </div>
            <div v-if="err(adv, 'order')" class="zj-err">{{ err(adv, 'order') }}</div>
            <button type="submit" class="zj-btn zj-btn--primary" :disabled="adv.processing">{{ t('co.submit') }}</button>
        </form>

        <form v-if="open === 'deliver'" class="zj-card zj-card-b" @submit.prevent="doDeliver">
            <div class="zj-card-h">{{ t('co.deliver') }} · {{ t('co.advanceOutstanding') }} {{ money(advance.outstanding) }}</div>
            <p class="zj-hint">{{ t('co.deliverHelp') }}</p>
            <div class="co-find">
                <label class="zj-field">{{ t('co.tag') }}<input v-model="tag" autocomplete="off" @keydown.enter.prevent="findPiece"></label>
                <button type="button" class="zj-btn" @click="findPiece">{{ t('co.find') }}</button>
            </div>
            <p v-if="notice" class="zj-err">{{ notice }}</p>
            <table v-if="pieces.length" class="zj-table">
                <thead><tr><th>{{ t('co.tag') }}</th><th>{{ t('co.description') }}</th><th>{{ t('co.purity') }}</th><th class="r">{{ t('co.weightRange') }}</th><th></th></tr></thead>
                <tbody><tr v-for="(p, i) in pieces" :key="p.id">
                    <td class="zj-num">{{ p.tag_no }}</td><td>{{ p.name || '' }}</td><td>{{ p.purity || '' }}</td><td class="r"><WeightText :weight="p.net_weight" compact /></td>
                    <td><button type="button" class="zj-btn zj-btn--sm" @click="pieces.splice(i, 1)">{{ t('co.remove') }}</button></td>
                </tr></tbody>
            </table>
            <div v-for="(p, i) in deliver.payments" :key="i" class="co-grid">
                <label class="zj-field">{{ t('co.method') }}<select v-model="p.method"><option v-for="m in saleMethods" :key="m" :value="m">{{ t(`co.method.${m}`) }}</option></select></label>
                <label class="zj-field">{{ t('co.amount') }}<input :value="p.amount" inputmode="decimal" @input="p.amount = cleanNumberInput($event.target.value)"></label>
                <button type="button" class="zj-btn zj-btn--sm" @click="deliver.payments.splice(i, 1)">{{ t('co.remove') }}</button>
            </div>
            <div v-for="(e, i) in deliverErrors()" :key="i" class="zj-err">{{ e }}</div>
            <div class="zj-actions">
                <button type="button" class="zj-btn" @click="deliver.payments.push({ method: 'cash', amount: '' })">{{ t('co.addPayment') }}</button>
                <button type="submit" class="zj-btn zj-btn--primary" :disabled="deliver.processing || !pieces.length">{{ t('co.submit') }}</button>
            </div>
        </form>

        <form v-if="open === 'cancel'" class="zj-card zj-card-b" @submit.prevent="doCancel">
            <div class="zj-card-h">{{ t('co.cancel') }}</div>
            <p v-if="advance.outstanding !== '0.00'" class="zj-hint">{{ t('co.cancelHelp') }} {{ money(advance.outstanding) }}</p>
            <div class="co-grid">
                <label class="zj-field">{{ t('co.reason') }}<input v-model="cancel.reason" maxlength="500"><span v-if="err(cancel, 'reason')" class="zj-err">{{ err(cancel, 'reason') }}</span></label>
                <label v-if="advance.outstanding !== '0.00'" class="zj-field">{{ t('co.refundMethod') }}
                    <select v-model="cancel.refund_method"><option value="">{{ t('co.choose') }}</option><option v-for="m in methods" :key="m" :value="m">{{ t(`co.method.${m}`) }}</option></select>
                    <span v-if="err(cancel, 'refund_method')" class="zj-err">{{ err(cancel, 'refund_method') }}</span></label>
                <label v-if="advance.outstanding !== '0.00'" class="zj-field">{{ t('co.reference') }}<input v-model="cancel.reference" maxlength="120"></label>
            </div>
            <div v-if="err(cancel, 'order')" class="zj-err">{{ err(cancel, 'order') }}</div>
            <button type="submit" class="zj-btn" :disabled="cancel.processing">{{ t('co.submit') }}</button>
        </form>

        <section class="zj-card zj-tablewrap">
            <div class="zj-card-h">{{ t('co.payments') }}</div>
            <p v-if="!order.payments.length" class="zj-empty">{{ t('co.none') }}</p>
            <table v-else class="zj-table">
                <thead><tr><th>{{ t('co.date') }}</th><th>{{ t('co.status') }}</th><th class="r">{{ t('co.amount') }}</th><th>{{ t('co.method') }}</th><th>{{ t('co.by') }}</th><th>{{ t('co.journal') }}</th></tr></thead>
                <tbody><tr v-for="p in order.payments" :key="p.id">
                    <td class="zj-num">{{ plain(p.date) }}</td><td>{{ t(`co.kind.${p.kind}`) }}</td><td class="r zj-num">{{ money(p.amount) }}</td>
                    <td>{{ t(`co.method.${p.method}`) }}<span v-if="p.reference" class="zj-muted"> · {{ p.reference }}</span></td>
                    <td>{{ p.by || '' }}</td><td class="zj-num">{{ p.journal_number || '' }}</td>
                </tr></tbody>
            </table>
        </section>
    </AppLayout>
</template>

<style scoped>
.co-facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; }
.co-facts > div { display: flex; flex-direction: column; gap: 2px; }
.co-photos { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 12px; }
.co-photos img { width: 96px; height: 96px; object-fit: cover; border-radius: 6px; }
.co-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin-bottom: 12px; align-items: end; }
.co-find { display: flex; gap: 8px; align-items: flex-end; margin-bottom: 8px; }
.co-line { display: flex; justify-content: space-between; gap: 8px; margin: 6px 0; }
.co-actions { margin-bottom: 16px; flex-wrap: wrap; }
.zj-card { margin-bottom: 16px; }
</style>
