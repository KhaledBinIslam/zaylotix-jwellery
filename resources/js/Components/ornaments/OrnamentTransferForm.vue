<script setup>
import { useForm } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';

/** Send pieces of one ornament to another branch, immediately. */
const props = defineProps({ product: { type: Object, required: true }, branches: { type: Array, required: true } });
const emit = defineEmits(['done']);
const { t } = useI18n();
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`);
const form = useForm({ client_uuid: newUuid(), to_shop_id: props.branches[0]?.id ?? '', quantity: '', note: '' });
function submit() {
    form.post(route('app.ornaments.transfer', props.product.id), { preserveScroll: true, onSuccess: () => emit('done') });
}
</script>

<template>
    <form @submit.prevent="submit">
        <p class="zj-hint">{{ t('orn.transferHelp') }}</p>
        <div class="zj-field">
            <label for="orn-t-to">{{ t('orn.toBranch') }}</label>
            <select id="orn-t-to" v-model="form.to_shop_id"><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></select>
            <div v-if="form.errors.to_shop_id" class="zj-err">{{ form.errors.to_shop_id }}</div>
        </div>
        <div class="zj-field">
            <label for="orn-t-qty">{{ t('orn.qty') }}</label>
            <input id="orn-t-qty" :value="form.quantity" inputmode="numeric" required @input="form.quantity = cleanNumberInput($event.target.value).replace(/[^0-9]/g, '')">
            <div v-if="form.errors.quantity" class="zj-err">{{ form.errors.quantity }}</div>
        </div>
        <div class="zj-field"><label for="orn-t-note">{{ t('orn.note') }}</label><input id="orn-t-note" v-model="form.note" maxlength="500"></div>
        <div v-if="form.errors.product" class="zj-alert is-bad" role="alert">{{ form.errors.product }}</div>
        <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" :disabled="form.processing">{{ form.processing ? t('orn.saving') : t('orn.transfer') }}</button>
    </form>
</template>
