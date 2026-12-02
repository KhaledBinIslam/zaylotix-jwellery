<script setup>
import { computed } from 'vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';

/**
 * A weight, entered the way a Bangladeshi jeweller says it: plain grams, or bhori / ana / ratti / point.
 * v-model is a plain object { mode: 'gram'|'traditional', gram, bhori, ana, ratti, point } of STRINGS — the server
 * does all conversion and arithmetic exactly (1 bhori = 11.664 g = 16 ana; 1 ana = 6 ratti; 1 ratti = 10 point).
 * Bangla digits are accepted and converted; nothing here ever turns text into a JavaScript number.
 */
const props = defineProps({
    modelValue: { type: Object, required: true },
    label: { type: String, default: '' },
    error: { type: String, default: '' },
});
const emit = defineEmits(['update:modelValue']);
const { t } = useI18n();

const mode = computed(() => props.modelValue.mode || 'gram');
function set(key, value) { emit('update:modelValue', { ...props.modelValue, [key]: value }); }
function onInput(key, event) {
    const cleaned = cleanNumberInput(event.target.value);
    if (cleaned !== event.target.value) event.target.value = cleaned;
    set(key, cleaned);
}
const parts = ['bhori', 'ana', 'ratti', 'point'];
</script>

<template>
    <div class="zj-field">
        <label>{{ label }}</label>
        <div class="zj-seg" role="group" :aria-label="label" style="margin-bottom:8px">
            <button type="button" :class="{ 'is-on': mode === 'gram' }" @click="set('mode', 'gram')">{{ t('calc.modeGram') }}</button>
            <button type="button" :class="{ 'is-on': mode === 'traditional' }" @click="set('mode', 'traditional')">{{ t('calc.modeTrad') }}</button>
        </div>

        <div v-if="mode === 'gram'" style="display:flex;align-items:center;gap:8px">
            <input :value="modelValue.gram" inputmode="decimal" autocomplete="off" placeholder="0.000" :aria-label="t('calc.gram')" @input="onInput('gram', $event)">
            <span class="zj-muted" style="font-weight:700">{{ t('calc.gram') }}</span>
        </div>

        <div v-else class="zj-row" style="gap:8px">
            <div v-for="p in parts" :key="p">
                <input :value="modelValue[p]" inputmode="decimal" autocomplete="off" placeholder="0" :aria-label="t('calc.' + p)" @input="onInput(p, $event)">
                <div class="zj-hint" style="text-align:center">{{ t('calc.' + p) }}</div>
            </div>
        </div>
        <div v-if="error" class="zj-err">{{ error }}</div>
    </div>
</template>
