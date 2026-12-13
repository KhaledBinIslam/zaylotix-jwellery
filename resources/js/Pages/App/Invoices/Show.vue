<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { confirmAsync } from '@/composables/useConfirm';
import { formatMoney, formatPlain } from '@/support/format';

/** One invoice, entirely from its stored snapshot. Cancelling is all-or-nothing, needs a reason and a confirmation. */
const props = defineProps({ invoice: Object, can: Object });
const { t, lang } = useI18n();
useFlashToast();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const plain = (v) => formatPlain(v, { lang: lang.value });
const nonZero = (v) => /[1-9]/.test(String(v ?? ''));

const form = useForm({ reason: '' });
async function cancel() {
    if (!form.reason.trim()) { form.setError('reason', t('invoices.cancelReason')); return; }
    if (!(await confirmAsync(t('invoices.cancelConfirm', { number: props.invoice.number })))) return;
    form.post(route('app.invoices.cancel', props.invoice.id), { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('invoices.title') + ' ' + invoice.number" />
    <AppLayout :title="t('invoices.title')">
        <div class="zj-pagehead">
            <div>
                <h1><span class="zj-num">{{ invoice.number }}</span> <span :class="['zj-badge', invoice.status === 'cancelled' ? 'is-warn' : '']">{{ t(`invoices.status.${invoice.status}`) }}</span></h1>
                <p>{{ plain(invoice.issue_date) }} · {{ invoice.branch }} · {{ invoice.party ? invoice.party.name : t('invoices.walkIn') }}<span v-if="invoice.party" class="zj-num"> · {{ invoice.party.phone }}</span></p>
            </div>
            <div class="zj-actions">
                <Link :href="route('app.invoices.index')" class="zj-btn">{{ t('common.back') }}</Link>
                <a :href="route('app.invoices.print', { invoice: invoice.id, paper: 'a4' })" class="zj-btn">{{ t('invoices.printA4') }}</a>
                <a :href="route('app.invoices.print', { invoice: invoice.id, paper: '80' })" class="zj-btn">{{ t('invoices.print80') }}</a>
                <a :href="route('app.invoices.print', { invoice: invoice.id, paper: '58' })" class="zj-btn">{{ t('invoices.print58') }}</a>
            </div>
        </div>

        <p v-if="invoice.status === 'cancelled'" class="zj-alert is-warn">{{ t('invoices.cancelledBy', { name: invoice.cancelled_by || '—', at: plain(invoice.cancelled_at), reason: invoice.cancel_reason }) }}</p>

        <section v-if="invoice.lines.length" class="zj-card">
            <div class="zj-card-h">{{ t('invoices.lines') }}</div>
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr><th>{{ t('sales.item') }}</th><th>{{ t('sales.net') }}</th><th>{{ t('sales.fine') }}</th><th class="r">{{ t('pos.rate') }}</th><th class="r">{{ t('sales.goldValue') }}</th><th class="r">{{ t('sales.wastage') }}</th><th class="r">{{ t('sales.making') }}</th><th class="r">{{ t('sales.stone') }}</th><th class="r">{{ t('sales.discount') }}</th><th class="r">{{ t('sales.tax') }}</th><th class="r">{{ t('sales.lineTotal') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="l in invoice.lines" :key="l.id">
                            <td><b class="zj-num">{{ l.tag_no }}</b> {{ l.name }}<br><span class="zj-muted">{{ l.category }} · {{ l.purity_code }}</span></td>
                            <td><WeightText :weight="l.net" /></td>
                            <td><WeightText :weight="l.fine" compact /></td>
                            <td class="r zj-num">{{ money(l.rate_per_bhori) }}<span v-if="l.rate_source === 'manual'" class="zj-muted" style="display:block">{{ t('invoices.rateManual') }}</span></td>
                            <td class="r zj-num">{{ money(l.gold_value) }}</td>
                            <td class="r zj-num">{{ money(l.wastage_amount) }}</td>
                            <td class="r zj-num">{{ money(l.making_charge) }}</td>
                            <td class="r zj-num">{{ money(l.stone_charge) }}</td>
                            <td class="r zj-num">{{ money(l.line_discount) }}</td>
                            <td class="r zj-num">{{ money(l.tax) }}</td>
                            <td class="r zj-num"><b>{{ money(l.line_total) }}</b></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="invoice.ornament_lines?.length" class="zj-card">
            <div class="zj-card-h">{{ t('orn.inv.section') }}</div>
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr><th>{{ t('sales.item') }}</th><th class="r">{{ t('orn.inv.qty') }}</th><th class="r">{{ t('orn.inv.unit') }}</th><th class="r">{{ t('sales.subtotal') }}</th><th class="r">{{ t('sales.discount') }}</th><th class="r">{{ t('sales.tax') }}</th><th class="r">{{ t('sales.lineTotal') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="o in invoice.ornament_lines" :key="`o${o.id}`">
                            <td><b class="zj-num">{{ o.code }}</b> {{ o.name }}<span v-if="o.category" class="zj-muted" style="display:block">{{ o.category }}</span></td>
                            <td class="r zj-num">{{ plain(String(o.quantity)) }}</td>
                            <td class="r zj-num">{{ money(o.unit_price) }}<span v-if="o.price_source === 'manual'" class="zj-muted" style="display:block">{{ t('orn.inv.manual') }}</span></td>
                            <td class="r zj-num">{{ money(o.subtotal) }}</td>
                            <td class="r zj-num">{{ money(o.line_discount) }}</td>
                            <td class="r zj-num">{{ money(o.tax) }}</td>
                            <td class="r zj-num"><b>{{ money(o.line_total) }}</b></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="invoice.old_gold" class="zj-card">
            <div class="zj-card-h">{{ t('invoices.oldGold') }} · <span class="zj-num">{{ t('invoices.oldGoldNo', { number: invoice.old_gold.number }) }}</span></div>
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr><th>{{ t('sales.purity') }}</th><th>{{ t('sales.gross') }}</th><th>{{ t('sales.net') }}</th><th>{{ t('sales.fine') }}</th><th class="r">{{ t('pos.rate') }}</th><th class="r">{{ t('oldgold.grossValue') }}</th><th class="r">{{ t('oldgold.deduction') }}</th><th class="r">{{ t('oldgold.value') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="l in invoice.old_gold.lines" :key="l.id">
                            <td>{{ l.purity_code }}<span v-if="l.description" class="zj-muted" style="display:block">{{ l.description }}</span></td>
                            <td><WeightText :weight="l.gross" compact /></td>
                            <td><WeightText :weight="l.net" /></td>
                            <td><WeightText :weight="l.fine" compact /></td>
                            <td class="r zj-num">{{ money(l.rate_per_bhori) }}</td>
                            <td class="r zj-num">{{ money(l.gross_value) }}</td>
                            <td class="r zj-num">−{{ money(l.deduction_amount) }}<span class="zj-muted" style="display:block">{{ t('invoices.deductionPct', { pct: plain(l.deduction_percent) }) }}</span></td>
                            <td class="r zj-num"><b>{{ money(l.value) }}</b></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <div class="zj-grid">
            <section class="zj-card">
                <div class="zj-card-h">{{ t('invoices.payments') }}</div>
                <div class="zj-card-b">
                    <p v-if="!invoice.payments.length" class="zj-muted">{{ t('invoices.noPayments') }}</p>
                    <table v-else class="zj-table"><tbody>
                        <tr v-for="p in invoice.payments" :key="p.id"><td>{{ t(`pos.method.${p.method}`) }}<span v-if="p.reference" class="zj-muted"> · {{ p.reference }}</span></td><td class="r zj-num">{{ money(p.amount) }}</td></tr>
                    </tbody></table>
                </div>
            </section>
            <section class="zj-card">
                <div class="zj-card-b">
                    <table class="zj-table"><tbody>
                        <tr><td>{{ t('sales.subtotal') }}</td><td class="r zj-num">{{ money(invoice.subtotal) }}</td></tr>
                        <tr v-if="nonZero(invoice.discount_total)"><td>{{ t('sales.discount') }}</td><td class="r zj-num">−{{ money(invoice.discount_total) }}</td></tr>
                        <tr v-if="nonZero(invoice.tax_total)"><td>{{ t('sales.tax') }}</td><td class="r zj-num">{{ money(invoice.tax_total) }}</td></tr>
                        <tr v-if="nonZero(invoice.round_off)"><td>{{ t('sales.roundOff') }}</td><td class="r zj-num">{{ money(invoice.round_off) }}</td></tr>
                        <tr><th>{{ t('sales.grandTotal') }}</th><th class="r zj-num">{{ money(invoice.grand_total) }}</th></tr>
                        <tr><td>{{ t('sales.paid') }}</td><td class="r zj-num">{{ money(invoice.paid_total) }}</td></tr>
                        <template v-if="invoice.old_gold">
                            <tr><td class="zj-muted">· {{ t('invoices.moneyPaid') }}</td><td class="r zj-num">{{ money(invoice.money_paid_total) }}</td></tr>
                            <tr><td class="zj-muted">· {{ t('invoices.oldGoldPaid') }}</td><td class="r zj-num">{{ money(invoice.old_gold.total_value) }}</td></tr>
                        </template>
                        <tr><th>{{ t('sales.due') }}</th><th class="r zj-num">{{ money(invoice.due_total) }}</th></tr>
                    </tbody></table>
                    <p class="zj-hint">{{ t('invoices.issuedBy', { name: invoice.created_by || '—', at: plain(invoice.created_at) }) }}</p>
                    <p v-if="invoice.journal_number" class="zj-hint">{{ t('invoices.journal', { number: plain(String(invoice.journal_number)) }) }}</p>
                    <p v-if="invoice.cancel_journal_number" class="zj-hint">{{ t('invoices.cancelJournal', { number: plain(String(invoice.cancel_journal_number)) }) }}</p>
                </div>
            </section>
        </div>

        <section v-if="can.cancel" class="zj-card">
            <div class="zj-card-h">{{ t('invoices.cancel') }}</div>
            <form class="zj-card-b" @submit.prevent="cancel">
                <label class="zj-field">{{ t('invoices.cancelReason') }}<textarea v-model="form.reason" maxlength="500" rows="2" /></label>
                <p v-if="form.errors.reason" class="zj-err">{{ form.errors.reason }}</p>
                <p v-if="form.errors.invoice" class="zj-err">{{ form.errors.invoice }}</p>
                <button type="submit" class="zj-btn zj-btn--danger" :disabled="form.processing">{{ t('invoices.cancel') }}</button>
            </form>
        </section>
        <p v-else-if="can.otherBranch && invoice.status === 'posted'" class="zj-hint">{{ t('invoices.otherBranch') }}</p>
    </AppLayout>
</template>
