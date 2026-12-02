<script setup>
import { computed } from 'vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney } from '@/support/format';
import WeightText from '@/Components/inventory/WeightText.vue';

/**
 * The ESTIMATE (never an invoice): weights always, price only when the shop has an approved rate for the purity.
 * `estimate` is the server's ItemPricing::estimate() result — exact strings, nothing computed here.
 */
const props = defineProps({ estimate: { type: Object, default: null }, loading: { type: Boolean, default: false }, showWeights: { type: Boolean, default: true } });
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const lines = computed(() => {
    const b = props.estimate?.breakdown;
    if (!b) return [];
    const optional = ['wastage_value', 'making_charge', 'stone_charge', 'discount', 'tax', 'round_off'];

    return b.lines.filter((l) => !(optional.includes(l.key) && /^-?0(\.0+)?$/.test(l.amount)));
});
</script>

<template>
    <div class="zj-card" style="box-shadow:none">
        <div class="zj-card-h" style="padding:10px 14px">
            {{ t('items.estimate.title') }}
            <span class="zj-badge is-warn">{{ t('items.estimate.badge') }}</span>
            <span v-if="loading" class="zj-muted" style="font-size:12.5px;font-weight:600">{{ t('calc.calculating') }}</span>
        </div>
        <div class="zj-card-b" style="padding:12px 14px;font-size:13.5px">
            <div v-if="!estimate" class="zj-muted">{{ t('items.estimate.empty') }}</div>
            <template v-else>
                <div v-if="showWeights && estimate.weights" style="margin-bottom:10px">
                    <div style="display:flex;justify-content:space-between"><span class="zj-muted">{{ t('items.net') }}</span><WeightText :weight="estimate.weights.net" /></div>
                    <div style="display:flex;justify-content:space-between;margin-top:6px"><span class="zj-muted">{{ t('items.fine') }}</span><WeightText :weight="estimate.weights.fine" /></div>
                </div>
                <div v-if="estimate.reason" class="zj-alert is-warn" role="status">{{ estimate.message || t('items.estimate.reason.' + estimate.reason) }}</div>
                <template v-if="estimate.breakdown">
                    <table class="zj-table">
                        <tbody>
                            <tr v-for="l in lines" :key="l.key" :style="l.key === 'grand_total' ? 'font-weight:800' : ''">
                                <td>{{ t('calc.line.' + l.key) }}</td><td class="r">{{ money(l.amount) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <div class="zj-hint">{{ t('items.estimate.rateUsed', { rate: money(estimate.rate.per_bhori), when: estimate.rate.effective_at }) }}</div>
                </template>
                <p class="zj-hint" style="margin-top:8px">{{ t('items.estimate.note') }}</p>
            </template>
        </div>
    </div>
</template>
