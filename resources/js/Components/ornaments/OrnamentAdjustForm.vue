<script setup>
import { computed, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';

/** Correct this branch's count of one ornament, with a reason. The sign is chosen, never computed from a number. */
const props = defineProps({ product: { type: Object, required: true } });
const emit = defineEmits(['done']);
const { t } = useI18n();
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`);
const direction = ref('remove');
const qty = ref('');
const form = useForm({ client_uuid: newUuid(), quantity_delta: '', reason: '' });
const delta = computed(() => (qty.value === '' ? '' : `${direction.value === 'remove' ? '-' : ''}${qty.value}`));
function submit() {
    form.transform((d) => ({ ...d, quantity_delta: delta.value }))
        .post(route('app.ornaments.adjust', props.product.id), { preserveScroll: true, onSuccess: () => emit('done') });
}
</script>

<template>
    <form @submit.prevent="submit">
        <p class="zj-hint">{{ t('orn.adjustHelp') }}</p>
        <div class="zj-field">
            <label for="orn-a-dir">{{ t('orn.direction') }}</label>
            <select id="orn-a-dir" v-model="direction"><option value="remove">{{ t('orn.dir.remove') }}</option><option value="add">{{ t('orn.dir.add') }}</option></select>
        </div>
        <div class="zj-field">
            <label for="orn-a-qty">{{ t('orn.qty') }}</label>
            <input id="orn-a-qty" :value="qty" inputmode="numeric" required @input="qty = cleanNumberInput($event.target.value).replace(/[^0-9]/g, '')">
            <div v-if="form.errors.quantity_delta" class="zj-err">{{ form.errors.quantity_delta }}</div>
        </div>
        <div class="zj-field">
            <label for="orn-a-reason">{{ t('orn.reason') }}</label><textarea id="orn-a-reason" v-model="form.reason" rows="3" maxlength="500" required />
            <div v-if="form.errors.reason" class="zj-err">{{ form.errors.reason }}</div>
        </div>
        <div v-if="form.errors.product" class="zj-alert is-bad" role="alert">{{ form.errors.product }}</div>
        <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" :disabled="form.processing">{{ form.processing ? t('orn.saving') : t('orn.adjust') }}</button>
    </form>
</template>
