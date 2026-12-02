<script setup>
import WeightInput from '@/Components/ui/WeightInput.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput, formatMoney } from '@/support/format';

/**
 * The old-gold pieces being taken in (used by the purchase screen and by the POS "old gold" section).
 * v-model is a list of { purity_id, description, gross_weight: WeightInput object, stone_weight: WeightInput object,
 * deduction_percent: '' } — strings only. The VALUE is never computed here: `quote` is the server's answer.
 */
const props = defineProps({
    modelValue: { type: Array, required: true },
    purities: { type: Array, required: true },
    deductionPercent: { type: String, default: '0' },
    quote: { type: Object, default: null },
    errors: { type: Object, default: () => ({}) },
    prefix: { type: String, default: 'lines' },
});
const emit = defineEmits(['update:modelValue']);
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });

const blankWeight = () => ({ mode: 'gram', gram: '', bhori: '', ana: '', ratti: '', point: '' });
const update = (rows) => emit('update:modelValue', rows);
function addLine() {
    update([...props.modelValue, { purity_id: props.purities[0]?.id ?? '', description: '', gross_weight: blankWeight(), stone_weight: blankWeight(), deduction_percent: '' }]);
}
function removeLine(i) { update(props.modelValue.filter((_, j) => j !== i)); }
function set(i, key, value) { update(props.modelValue.map((r, j) => (j === i ? { ...r, [key]: value } : r))); }
function setNumber(i, key, event) {
    const cleaned = cleanNumberInput(event.target.value);
    if (cleaned !== event.target.value) event.target.value = cleaned;
    set(i, key, cleaned);
}
const err = (i, k) => (props.errors[`${props.prefix}.${i}.${k}`] || props.errors[`${props.prefix}.${i}`] || [])[0] || '';
const q = (i) => props.quote?.lines?.[i] || null;
</script>

<template>
    <div>
        <p class="zj-hint">{{ t('oldgold.shopDeduction', { percent: deductionPercent }) }}</p>
        <p v-if="!modelValue.length" class="zj-empty">{{ t('oldgold.noLines') }}</p>
        <div v-for="(row, i) in modelValue" :key="i" class="og-line">
            <div class="og-row">
                <label class="zj-field">{{ t('oldgold.purity') }}
                    <select :value="row.purity_id" @change="set(i, 'purity_id', Number($event.target.value))">
                        <option v-for="p in purities" :key="p.id" :value="p.id">{{ p.code }} — {{ p.per_bhori ? money(p.per_bhori) : t('oldgold.noRate') }}</option>
                    </select>
                </label>
                <label class="zj-field">{{ t('oldgold.description') }}<input :value="row.description" maxlength="255" @input="set(i, 'description', $event.target.value)"></label>
                <button type="button" class="zj-btn zj-btn--sm" @click="removeLine(i)">{{ t('oldgold.remove') }}</button>
            </div>
            <WeightInput :model-value="row.gross_weight" :label="t('oldgold.gross')" :error="err(i, 'gross_weight')" @update:model-value="set(i, 'gross_weight', $event)" />
            <WeightInput :model-value="row.stone_weight" :label="t('oldgold.stone')" :error="err(i, 'stone_weight')" @update:model-value="set(i, 'stone_weight', $event)" />
            <label class="zj-field">{{ t('oldgold.deductionOverride') }}<input :value="row.deduction_percent" inputmode="decimal" :placeholder="deductionPercent" @input="setNumber(i, 'deduction_percent', $event)"></label>
            <p v-if="err(i, 'purity_id') || err(i, 'deduction_percent')" class="zj-err">{{ err(i, 'purity_id') || err(i, 'deduction_percent') }}</p>
            <p v-if="q(i)" class="zj-num">
                {{ t('oldgold.fine') }} {{ q(i).fine_weight }} {{ t('calc.gram') }} · {{ t('oldgold.rate') }} {{ money(q(i).rate_per_bhori) }} ·
                {{ t('oldgold.grossValue') }} {{ money(q(i).gross_value) }} · {{ t('oldgold.deduction') }} {{ q(i).deduction_percent }}% −{{ money(q(i).deduction_amount) }} →
                <b>{{ money(q(i).value) }}</b>
            </p>
        </div>
        <button type="button" class="zj-btn zj-btn--sm" @click="addLine">{{ t('oldgold.addLine') }}</button>
        <p v-if="quote" class="og-total"><b>{{ t('oldgold.totalValue') }}: <span class="zj-num">{{ money(quote.totals.total_value) }}</span></b></p>
    </div>
</template>

<style scoped>
.og-line { border-top: 1px solid var(--zj-line, #e5e7eb); padding: 10px 0; }
.og-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; }
.og-row .zj-field { flex: 1 1 140px; min-width: 0; }
.og-total { margin-top: 8px; }
</style>
