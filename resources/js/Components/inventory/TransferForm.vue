<script setup>
import { useForm } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';

const props = defineProps({ item: { type: Object, required: true }, targets: { type: Array, required: true } });
const emit = defineEmits(['done']);
const { t } = useI18n();
const form = useForm({ item_id: props.item.id, to_shop_id: props.targets[0]?.id ?? '', note: '' });
function submit() { form.post(route('app.transfers.store'), { preserveScroll: true, onSuccess: () => emit('done') }); }
</script>

<template>
    <form @submit.prevent="submit">
        <p class="zj-hint" style="margin:0 0 10px">{{ t('items.transfer.help') }}</p>
        <div v-if="!targets.length" class="zj-alert is-warn">{{ t('items.transfer.noBranch') }}</div>
        <template v-else>
            <div class="zj-field">
                <label>{{ t('items.transfer.to') }}</label>
                <select v-model="form.to_shop_id"><option v-for="b in targets" :key="b.id" :value="b.id">{{ b.name }}</option></select>
                <div v-if="form.errors.to_shop_id" class="zj-err">{{ form.errors.to_shop_id }}</div>
            </div>
            <div class="zj-field"><label>{{ t('common.note') }}</label><input v-model="form.note" maxlength="500"></div>
            <div v-if="form.errors.item" class="zj-alert is-bad" style="margin-bottom:10px" role="alert">{{ form.errors.item }}</div>
            <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" :disabled="form.processing">{{ t('items.transfer.submit') }}</button>
        </template>
    </form>
</template>
