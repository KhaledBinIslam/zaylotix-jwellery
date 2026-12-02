<script setup>
import { useI18n } from '@/composables/useI18n';
import { formatGrams, toBnDigits } from '@/support/format';

// The stock ledger of one piece, newest first. Rows are append-only on the server; this only reads them.
defineProps({ movements: { type: Array, required: true } });
const { t, lang } = useI18n();
const g = (v) => (v === null || v === undefined ? '—' : formatGrams(v, { lang: lang.value }));
const changed = (w) => w.before !== null && w.before !== w.after;
const when = (s) => (lang.value === 'bn' ? toBnDigits(s) : s);
</script>

<template>
    <div class="zj-tablewrap">
        <table class="zj-table">
            <thead><tr><th>{{ t('common.date') }}</th><th>{{ t('items.mv.type') }}</th><th>{{ t('items.mv.change') }}</th><th>{{ t('items.mv.by') }}</th></tr></thead>
            <tbody>
                <tr v-for="m in movements" :key="m.id">
                    <td style="white-space:nowrap">{{ when(m.at) }}</td>
                    <td>
                        <b>{{ t('items.mv.' + m.type) }}</b>
                        <div v-if="m.branch" class="zj-hint">{{ m.branch }}<span v-if="m.counterpart"> ⇄ {{ m.counterpart }}</span></div>
                        <div v-if="m.reference" class="zj-hint">{{ m.reference }}</div>
                        <div v-if="m.reason" class="zj-hint">{{ m.reason }}</div>
                    </td>
                    <td class="zj-num">
                        <template v-if="changed(m.gross) || changed(m.fine)">
                            {{ t('items.gross') }}: {{ g(m.gross.before) }} → {{ g(m.gross.after) }}<br>
                            {{ t('items.fine') }}: {{ g(m.fine.before) }} → {{ g(m.fine.after) }}
                        </template>
                        <template v-else>{{ t('items.net') }}: {{ g(m.net.after) }}</template>
                        <div v-if="m.status.before !== m.status.after" class="zj-hint">{{ m.status.before ? t('items.status.' + m.status.before) : '—' }} → {{ t('items.status.' + m.status.after) }}</div>
                    </td>
                    <td>{{ m.by }}<div v-if="m.approved_by" class="zj-hint">{{ t('items.mv.approvedBy') }}: {{ m.approved_by }}</div></td>
                </tr>
            </tbody>
        </table>
    </div>
</template>
