<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { confirmAsync } from '@/composables/useConfirm';
import { formatMoney, formatPlain } from '@/support/format';

/** One old-gold transaction, entirely from its stored snapshot. A purchase is cancelled by reversal; an exchange with its invoice. */
const props = defineProps({ transaction: Object, can: Object });
const { t, lang } = useI18n();
useFlashToast();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const plain = (v) => formatPlain(v, { lang: lang.value });
const nonZero = (v) => /[1-9]/.test(String(v ?? ''));

const form = useForm({ reason: '' });
async function cancel() {
    if (!form.reason.trim()) { form.setError('reason', t('oldgold.cancelReason')); return; }
    if (!(await confirmAsync(t('oldgold.cancelConfirm')))) return;
    form.post(route('app.oldGold.cancel', props.transaction.id), { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('oldgold.title') + ' ' + transaction.number" />
    <AppLayout :title="t('oldgold.title')">
        <div class="zj-pagehead">
            <div>
                <h1><span class="zj-num">{{ transaction.number }}</span> <span :class="['zj-badge', transaction.status === 'cancelled' ? 'is-warn' : '']">{{ t(`oldgold.status.${transaction.status}`) }}</span></h1>
                <p>{{ t(`oldgold.type.${transaction.type}`) }} · {{ plain(transaction.date) }} · {{ transaction.branch }}<template v-if="transaction.party"> · {{ transaction.party.name }} <span class="zj-num">{{ transaction.party.phone }}</span></template></p>
            </div>
            <div class="zj-actions">
                <Link :href="route('app.oldGold.index')" class="zj-btn">{{ t('oldgold.back') }}</Link>
                <Link v-if="transaction.invoice" :href="route('app.invoices.show', transaction.invoice.id)" class="zj-btn">{{ t('oldgold.invoice') }} {{ transaction.invoice.number }}</Link>
                <a :href="route('app.oldGold.print', { transaction: transaction.id, paper: 'a4' })" class="zj-btn">{{ t('oldgold.print') }}</a>
            </div>
        </div>

        <p v-if="transaction.status === 'cancelled'" class="zj-alert is-warn">{{ t('oldgold.cancelledBy') }}: {{ transaction.cancelled_by || '—' }} · {{ plain(transaction.cancelled_at) }} · {{ transaction.cancel_reason }}</p>

        <section class="zj-card">
            <div class="zj-card-h">{{ t('oldgold.lines') }}</div>
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr><th>{{ t('oldgold.purity') }}</th><th>{{ t('oldgold.gross') }}</th><th>{{ t('oldgold.net') }}</th><th>{{ t('oldgold.fine') }}</th><th class="r">{{ t('oldgold.rate') }}</th><th class="r">{{ t('oldgold.grossValue') }}</th><th class="r">{{ t('oldgold.deduction') }}</th><th class="r">{{ t('oldgold.value') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="l in transaction.lines" :key="l.id">
                            <td><b>{{ l.purity_code }}</b> <span v-if="l.description" class="zj-muted">{{ l.description }}</span></td>
                            <td><WeightText :weight="l.gross" /></td>
                            <td><WeightText :weight="l.net" /></td>
                            <td><WeightText :weight="l.fine" compact /></td>
                            <td class="r zj-num">{{ money(l.rate_per_bhori) }}</td>
                            <td class="r zj-num">{{ money(l.gross_value) }}</td>
                            <td class="r zj-num">{{ plain(l.deduction_percent) }}% −{{ money(l.deduction_amount) }}</td>
                            <td class="r zj-num"><b>{{ money(l.value) }}</b></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="zj-card">
            <div class="zj-card-b">
                <table class="zj-table"><tbody>
                    <tr><td>{{ t('oldgold.grossValue') }}</td><td class="r zj-num">{{ money(transaction.gross_value) }}</td></tr>
                    <tr v-if="nonZero(transaction.deduction_total)"><td>{{ t('oldgold.deduction') }}</td><td class="r zj-num">−{{ money(transaction.deduction_total) }}</td></tr>
                    <tr><th>{{ t('oldgold.totalValue') }}</th><th class="r zj-num">{{ money(transaction.total_value) }}</th></tr>
                    <tr v-for="p in transaction.payments" :key="p.id"><td>{{ t(`oldgold.method.${p.method}`) }}<span v-if="p.reference" class="zj-muted"> · {{ p.reference }}</span></td><td class="r zj-num">{{ money(p.amount) }}</td></tr>
                </tbody></table>
                <p class="zj-hint">{{ t('oldgold.createdBy') }}: {{ transaction.created_by || '—' }} · {{ plain(transaction.created_at) }}</p>
                <p v-if="transaction.journal_number" class="zj-hint">{{ t('oldgold.journal') }}: {{ plain(String(transaction.journal_number)) }}</p>
                <p v-if="transaction.cancel_journal_number" class="zj-hint">{{ t('oldgold.cancelJournal') }}: {{ plain(String(transaction.cancel_journal_number)) }}</p>
            </div>
        </section>

        <section v-if="can.cancel" class="zj-card">
            <div class="zj-card-h">{{ t('oldgold.cancel') }}</div>
            <form class="zj-card-b" @submit.prevent="cancel">
                <label class="zj-field">{{ t('oldgold.cancelReason') }}<textarea v-model="form.reason" maxlength="500" rows="2" /></label>
                <p v-if="form.errors.reason" class="zj-err">{{ form.errors.reason }}</p>
                <p v-if="form.errors.transaction" class="zj-err">{{ form.errors.transaction }}</p>
                <button type="submit" class="zj-btn zj-btn--danger" :disabled="form.processing">{{ t('oldgold.cancel') }}</button>
            </form>
        </section>
        <p v-else-if="transaction.type === 'exchange' && transaction.status === 'posted'" class="zj-hint">{{ t('oldgold.viaInvoice') }}</p>
        <p v-else-if="can.otherBranch && transaction.status === 'posted'" class="zj-hint">{{ t('oldgold.otherBranch') }}</p>
    </AppLayout>
</template>
