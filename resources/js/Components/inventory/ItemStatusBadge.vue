<script setup>
import { useI18n } from '@/composables/useI18n';

defineProps({ status: { type: String, required: true } });
const { t } = useI18n();
const tone = { in_stock: 'is-good', reserved: 'is-info', transferring: 'is-warn', sold: '', written_off: 'is-bad' };
</script>

<template>
    <span class="zj-badge" :class="tone[status] || ''">{{ t('items.status.' + status) }}</span>
</template>
