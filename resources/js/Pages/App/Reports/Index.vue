<script setup>
import { Head, Link } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';

/** The reports hub: one card per report this business can open (mortgage only with the feature). */
defineProps({ reports: { type: Array, required: true }, can: { type: Object, default: () => ({}) } });
const { t } = useI18n();
</script>

<template>
    <Head :title="t('reports.title')" />
    <AppLayout :title="t('reports.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('reports.title') }}</h1><p>{{ t('reports.subtitle') }}</p></div>
        </div>
        <div class="zj-grid cols-3" style="margin-top:16px">
            <Link v-for="r in reports" :key="r" :href="route(`app.reports.${r}`)" class="zj-card zj-card-b rp-card">
                <strong>{{ t(`reports.r.${r}`) }}</strong>
                <span class="zj-muted">{{ t(`reports.d.${r}`) }}</span>
            </Link>
        </div>
    </AppLayout>
</template>

<style scoped>
.rp-card { display: flex; flex-direction: column; gap: 6px; text-decoration: none; color: inherit; }
</style>
