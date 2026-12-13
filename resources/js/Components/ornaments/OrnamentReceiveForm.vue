<script setup>
import { useForm } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';

/** Receive pieces of one ornament at this branch. A fresh client_uuid per sheet: a double tap never adds stock twice. */
const props = defineProps({ product: { type: Object, required: true }, suppliers: { type: Array, default: () => [] } });
const emit = defineEmits(['done']);
const { t } = useI18n();
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`);
const form = useForm({ client_uuid: newUuid(), quantity: '', unit_cost: props.product.cost_price ?? '', source: 'purchase', paid_with: 'cash', supplier_party_id: '', note: '' });
const digits = (v) => cleanNumberInput(v).replace(/[^0-9]/g, '');
function submit() {
    form.transform((d) => ({ ...d, paid_with: d.source === 'purchase' ? d.paid_with : '' }))
        .post(route('app.ornaments.receive', props.product.id), { preserveScroll: true, onSuccess: () => emit('done') });
}
</script>

<template>
    <form @submit.prevent="submit">
        <p class="zj-hint">{{ t('orn.receiveHelp') }}</p>
        <div class="zj-field">
            <label for="orn-r-qty">{{ t('orn.qty') }}</label>
            <input id="orn-r-qty" :value="form.quantity" inputmode="numeric" required @input="form.quantity = digits($event.target.value)">
            <div v-if="form.errors.quantity" class="zj-err">{{ form.errors.quantity }}</div>
        </div>
        <div class="zj-field">
            <label for="orn-r-cost">{{ t('orn.unitCost') }}</label>
            <input id="orn-r-cost" :value="form.unit_cost" inputmode="decimal" @input="form.unit_cost = cleanNumberInput($event.target.value)">
            <div v-if="form.errors.unit_cost" class="zj-err">{{ form.errors.unit_cost }}</div>
        </div>
        <div class="zj-field">
            <label for="orn-r-src">{{ t('orn.source') }}</label>
            <select id="orn-r-src" v-model="form.source"><option value="purchase">{{ t('orn.source.purchase') }}</option><option value="opening">{{ t('orn.source.opening') }}</option></select>
        </div>
        <template v-if="form.source === 'purchase'">
            <div class="zj-field">
                <label for="orn-r-paid">{{ t('orn.paidWith') }}</label>
                <select id="orn-r-paid" v-model="form.paid_with"><option v-for="m in ['cash', 'bank', 'bkash', 'nagad', 'credit']" :key="m" :value="m">{{ t(`orn.paid.${m}`) }}</option></select>
                <div v-if="form.errors.paid_with" class="zj-err">{{ form.errors.paid_with }}</div>
            </div>
            <div class="zj-field">
                <label for="orn-r-sup">{{ t('orn.supplier') }}</label>
                <select id="orn-r-sup" v-model="form.supplier_party_id"><option value="">{{ t('orn.supplierNone') }}</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                <div v-if="form.errors.supplier_party_id" class="zj-err">{{ form.errors.supplier_party_id }}</div>
            </div>
        </template>
        <div class="zj-field"><label for="orn-r-note">{{ t('orn.note') }}</label><input id="orn-r-note" v-model="form.note" maxlength="500"></div>
        <div v-if="form.errors.product || form.errors.source" class="zj-alert is-bad" role="alert">{{ form.errors.product || form.errors.source }}</div>
        <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" :disabled="form.processing">{{ form.processing ? t('orn.saving') : t('orn.receive') }}</button>
    </form>
</template>
