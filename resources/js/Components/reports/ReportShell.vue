<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';

/**
 * Frame of every report page: title, period + branch filter, CSV download. The branch list is only sent to the owner;
 * anybody else always sees their own branch (the server enforces it — the form just does not offer a choice).
 * `single` = a one-day report (daily summary): one date instead of from/to.
 */
const props = defineProps({
    name: { type: String, required: true },          // report key, e.g. 'sales', 'oldGold'
    filters: { type: Object, required: true },
    branches: { type: Array, default: () => [] },
    can: { type: Object, default: () => ({}) },
    single: { type: Boolean, default: false },
    asOfOnly: { type: Boolean, default: false },      // dues: only the "to" date matters
});
const { t } = useI18n();
const f = reactive({ from: props.filters.from, to: props.filters.to, branch: props.filters.branch ?? '' });
const params = computed(() => {
    const p = props.single ? { date: f.to } : (props.asOfOnly ? { from: f.to, to: f.to } : { from: f.from, to: f.to });
    if (f.branch !== '' && f.branch !== null) p.branch = f.branch;
    return p;
});
function apply() { router.get(route(`app.reports.${props.name}`), params.value, { preserveState: false }); }
const exportHref = computed(() => route(`app.reports.${props.name}.export`, params.value));
</script>

<template>
    <Head :title="t(`reports.r.${name}`)" />
    <AppLayout :title="t(`reports.r.${name}`)">
        <div class="zj-pagehead">
            <div><h1>{{ t(`reports.r.${name}`) }}</h1><p>{{ t(`reports.d.${name}`) }}</p></div>
            <div class="zj-actions">
                <Link :href="route('app.reports.index')" class="zj-btn">{{ t('reports.back') }}</Link>
                <a v-if="can.export" :href="exportHref" class="zj-btn zj-btn--primary">{{ t('reports.export') }}</a>
            </div>
        </div>

        <form class="zj-card zj-card-b rp-filter" @submit.prevent="apply">
            <label v-if="!single && !asOfOnly">{{ t('reports.from') }} <input v-model="f.from" type="date"></label>
            <label>{{ single ? t('reports.date') : (asOfOnly ? t('reports.asOf') : t('reports.to')) }} <input v-model="f.to" type="date"></label>
            <label v-if="branches.length">{{ t('reports.branch') }}
                <select v-model="f.branch">
                    <option value="">{{ t('reports.allBranches') }}</option>
                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option>
                </select>
            </label>
            <button type="submit" class="zj-btn">{{ t('reports.show') }}</button>
        </form>

        <slot />
    </AppLayout>
</template>

<style scoped>
.rp-filter { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; margin: 16px 0; }
.rp-filter label { display: flex; flex-direction: column; gap: 4px; flex: 1 1 140px; min-width: 0; font-size: 13px; }
</style>
