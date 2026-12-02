<script setup>
import { useForm } from '@inertiajs/vue3';
import { confirmAsync } from '@/composables/useConfirm';
import { useI18n } from '@/composables/useI18n';

const props = defineProps({ item: { type: Object, required: true } });
const emit = defineEmits(['done']);
const { t } = useI18n();
const form = useForm({ reason: '' });
async function submit() {
    if (!(await confirmAsync(t('items.writeoff.confirm', { tag: props.item.tag_no })))) return;
    form.post(route('app.items.writeoff', props.item.id), { preserveScroll: true, onSuccess: () => emit('done') });
}
</script>

<template>
    <form @submit.prevent="submit">
        <div class="zj-alert is-warn" style="margin-bottom:12px">{{ t('items.writeoff.help') }}</div>
        <div class="zj-field">
            <label>{{ t('items.adjust.reason') }}</label><textarea v-model="form.reason" rows="3" maxlength="500" required />
            <div v-if="form.errors.reason" class="zj-err">{{ form.errors.reason }}</div>
        </div>
        <div v-if="form.errors.item" class="zj-alert is-bad" style="margin-bottom:10px" role="alert">{{ form.errors.item }}</div>
        <button type="submit" class="zj-btn zj-btn--danger zj-btn--block" :disabled="form.processing">{{ t('items.writeoff.submit') }}</button>
    </form>
</template>
