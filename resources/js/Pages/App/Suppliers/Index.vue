<script setup>
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PartyList from '@/Components/parties/PartyList.vue';
import { useI18n } from '@/composables/useI18n';

defineProps({ parties: Object, filters: Object, can: Object, duplicates: { type: Object, default: null } });
const { t } = useI18n();
</script>

<template>
    <Head :title="t('suppliers.title')" />
    <AppLayout :title="t('suppliers.title')">
        <PartyList role="supplier" :parties="parties" :filters="filters" :can="can" :duplicates="duplicates" />
    </AppLayout>
</template>
