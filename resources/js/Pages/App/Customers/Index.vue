<script setup>
import { Head } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import PartyList from '@/Components/parties/PartyList.vue';
import { useI18n } from '@/composables/useI18n';

defineProps({ parties: Object, filters: Object, can: Object, duplicates: { type: Object, default: null } });
const { t } = useI18n();
</script>

<template>
    <Head :title="t('customers.title')" />
    <AppLayout :title="t('customers.title')">
        <PartyList role="customer" :parties="parties" :filters="filters" :can="can" :duplicates="duplicates" />
    </AppLayout>
</template>
