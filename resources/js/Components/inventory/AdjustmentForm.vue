<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import WeightInput from '@/Components/ui/WeightInput.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';

/** Request a weight / purity / cost correction. Nothing changes until a DIFFERENT person approves it. */
const props = defineProps({ item: { type: Object, required: true }, purities: { type: Array, required: true }, canSeeCost: { type: Boolean, default: false } });
const emit = defineEmits(['done']);
const { t, lang } = useI18n();
const gramWeight = (g) => ({ mode: 'gram', gram: g === '0' ? '' : g, bhori: '', ana: '', ratti: '', point: '' });
const usable = computed(() => props.purities.filter((p) => p.is_active && p.configured));
const form = useForm({ gross: gramWeight(props.item.gross.grams), stone: gramWeight(props.item.stone?.grams ?? '0'), purity_id: props.item.purity?.id ?? '', cost_price: '', reason: '' });
function submit() {
    form.transform((d) => ({ ...d, purity_id: d.purity_id === props.item.purity?.id ? '' : d.purity_id }))
        .post(route('app.items.adjustments.store', props.item.id), { preserveScroll: true, onSuccess: () => emit('done') });
}
</script>

<template>
    <form @submit.prevent="submit">
        <div class="zj-alert" style="margin-bottom:12px">{{ t('items.adjust.help') }}</div>
        <WeightInput v-model="form.gross" :label="t('calc.grossWeight')" :error="form.errors.gross_weight || form.errors.gross" />
        <WeightInput v-model="form.stone" :label="t('calc.stoneWeight')" :error="form.errors.stone_weight" />
        <div class="zj-field">
            <label>{{ t('calc.purity') }}</label>
            <select v-model="form.purity_id"><option v-for="p in usable" :key="p.id" :value="p.id">{{ lang === 'en' ? p.label_en : p.label_bn }} ({{ p.code }})</option></select>
            <div v-if="form.errors.purity_id" class="zj-err">{{ form.errors.purity_id }}</div>
        </div>
        <div v-if="canSeeCost" class="zj-field">
            <label>{{ t('items.cost') }}</label>
            <input :value="form.cost_price" inputmode="decimal" placeholder="0" @input="form.cost_price = cleanNumberInput($event.target.value)">
            <div v-if="form.errors.cost_price" class="zj-err">{{ form.errors.cost_price }}</div>
        </div>
        <div class="zj-field">
            <label>{{ t('items.adjust.reason') }}</label><textarea v-model="form.reason" rows="3" maxlength="500" required />
            <div v-if="form.errors.reason" class="zj-err">{{ form.errors.reason }}</div>
        </div>
        <div v-if="form.errors.item" class="zj-alert is-bad" style="margin-bottom:10px" role="alert">{{ form.errors.item }}</div>
        <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" :disabled="form.processing">{{ form.processing ? t('common.saving') : t('items.adjust.submit') }}</button>
    </form>
</template>
