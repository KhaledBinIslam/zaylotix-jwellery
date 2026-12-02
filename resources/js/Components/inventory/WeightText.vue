<script setup>
import { useI18n } from '@/composables/useI18n';
import { formatGrams, toBnDigits } from '@/support/format';

// A weight as the server hands it over: exact grams plus the jeweller's words (bhori/ana/ratti/point). Nothing is converted here.
defineProps({ weight: { type: Object, default: null }, compact: { type: Boolean, default: false } });
const { lang } = useI18n();
</script>

<template>
    <span v-if="weight" class="zj-num">
        <b>{{ formatGrams(weight.grams, { lang }) }}</b>
        <span v-if="!compact" class="zj-muted" style="display:block;font-size:12px;font-weight:500">{{ lang === 'bn' ? toBnDigits(weight.text_bn) : weight.text_en }}</span>
    </span>
    <span v-else>—</span>
</template>
