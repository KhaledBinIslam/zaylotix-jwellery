<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, formatPlain } from '@/support/format';

const props = defineProps({ journal: Object, can: Object });
const { t, lang } = useI18n();
const m = (v) => formatMoney(v, { lang: lang.value });
const g = (v) => formatPlain(String(v).replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, ''), { lang: lang.value });
const reverse = useForm({ reason: '' });
const submit = () => reverse.post(route('app.accounts.reverse', props.journal.id), { preserveScroll: true });
</script>

<template>
    <Head :title="`#${journal.id}`" />
    <AppLayout :title="`#${journal.id}`">
        <div class="zj-pagehead">
            <div><h1>{{ t('accounts.journal.no') }} {{ journal.id }}</h1><p>{{ journal.date }} — {{ journal.memo }}</p></div>
            <Link class="zj-btn zj-btn--sm" :href="route('app.accounts.index')">{{ t('ledger.back') }}</Link>
        </div>

        <div class="zj-card" style="margin-bottom:16px">
            <div class="zj-card-h">{{ t('accounts.journal.lines') }}</div>
            <div class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('accounts.col.code') }}</th><th>{{ t('ledger.col.debit') }}</th><th>{{ t('ledger.col.credit') }}</th></tr></thead>
                <tbody>
                    <tr v-for="(l, i) in journal.money_lines" :key="'m' + i">
                        <td>{{ l.account_code }}<span v-if="l.memo" class="zj-muted"> — {{ l.memo }}</span></td>
                        <td class="zj-num">{{ l.side === 'D' ? m(l.amount) : '' }}</td><td class="zj-num">{{ l.side === 'C' ? m(l.amount) : '' }}</td>
                    </tr>
                </tbody>
            </table></div>
            <div v-if="journal.gold_lines.length" class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('accounts.col.code') }}</th><th>{{ t('ledger.col.purity') }}</th><th>{{ t('ledger.col.in') }}</th><th>{{ t('ledger.col.out') }}</th></tr></thead>
                <tbody>
                    <tr v-for="(l, i) in journal.gold_lines" :key="'g' + i">
                        <td>{{ l.account_code }}</td><td>{{ l.purity }}</td>
                        <td class="zj-num">{{ l.direction === 'in' ? g(l.fine_grams) : '' }}</td><td class="zj-num">{{ l.direction === 'out' ? g(l.fine_grams) : '' }}</td>
                    </tr>
                </tbody>
            </table></div>
        </div>

        <div v-if="journal.is_reversal" class="zj-alert">{{ t('accounts.journal.reversal') }} ← #{{ journal.reversal_of_id }}</div>

        <form v-if="can.correct && !journal.is_reversal" class="zj-card zj-card-b" @submit.prevent="submit">
            <b>{{ t('accounts.reverse') }}</b>
            <p class="zj-muted">{{ t('accounts.reverse.help') }}</p>
            <label>{{ t('ledger.reason') }}<input v-model="reverse.reason" class="zj-field"></label>
            <div v-for="(msg, k) in reverse.errors" :key="k" class="zj-alert" role="alert">{{ msg }}</div>
            <button class="zj-btn zj-btn--danger" :disabled="reverse.processing" type="submit">{{ t('accounts.reverse') }}</button>
        </form>
    </AppLayout>
</template>
