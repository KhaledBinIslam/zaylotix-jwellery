<script setup>
import { Head, router } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { useI18n } from '@/composables/useI18n';

const props = defineProps({ logs: Object, filters: Object, users: Array, branches: Array });
const { t } = useI18n();

const f = reactive({
    from: props.filters?.from || '',
    to: props.filters?.to || '',
    q: props.filters?.q || '',
    action: props.filters?.action || '',
    user_id: props.filters?.user_id || '',
    shop_id: props.filters?.shop_id || '',
    sensitive: !!props.filters?.sensitive,
});
const open = ref(new Set());

function apply() {
    const query = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== '' && v !== false));
    router.get(route('app.activity'), query, { preserveState: true, replace: true });
}
function reset() {
    Object.assign(f, { from: '', to: '', q: '', action: '', user_id: '', shop_id: '', sensitive: false });
    apply();
}
function toggle(id) {
    const next = new Set(open.value);
    next.has(id) ? next.delete(id) : next.add(id);
    open.value = next;
}
function verify() {
    router.post(route('app.activity.verify'), {}, { preserveScroll: true });
}
const pretty = (v) => (v !== null && typeof v === 'object' ? JSON.stringify(v, null, 1) : String(v));
</script>

<template>
    <Head :title="t('activity.title')" />
    <AppLayout :title="t('activity.title')">
        <div class="zj-pagehead">
            <div>
                <h1>{{ t('activity.title') }}</h1>
                <p>{{ t('activity.subtitle') }}</p>
            </div>
            <div class="zj-actions">
                <button type="button" class="zj-btn" :title="t('activity.verifyHelp')" @click="verify">{{ t('activity.verify') }}</button>
            </div>
        </div>

        <form class="zj-card zj-card-b" style="margin-bottom:16px" @submit.prevent="apply">
            <div class="zj-row">
                <div class="zj-field"><label>{{ t('range.from') }}</label><input v-model="f.from" type="date"></div>
                <div class="zj-field"><label>{{ t('range.to') }}</label><input v-model="f.to" type="date"></div>
                <div class="zj-field"><label>{{ t('activity.search') }}</label><input v-model="f.q" type="search"></div>
                <div class="zj-field"><label>{{ t('activity.action') }}</label><input v-model="f.action" type="text"></div>
            </div>
            <div class="zj-row">
                <div class="zj-field">
                    <label>{{ t('activity.who') }}</label>
                    <select v-model="f.user_id"><option value="">{{ t('activity.allUsers') }}</option><option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option></select>
                </div>
                <div v-if="branches.length > 1" class="zj-field">
                    <label>{{ t('activity.branch') }}</label>
                    <select v-model="f.shop_id"><option value="">{{ t('activity.allBranches') }}</option><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></select>
                </div>
                <div class="zj-field" style="display:flex;align-items:flex-end">
                    <label style="display:flex;gap:8px;align-items:center;margin:0;font-size:13.5px;color:var(--tx)"><input v-model="f.sensitive" type="checkbox"> {{ t('activity.sensitiveOnly') }}</label>
                </div>
            </div>
            <div style="display:flex;gap:8px"><button type="submit" class="zj-btn zj-btn--primary">{{ t('common.apply') }}</button><button type="button" class="zj-btn" @click="reset">{{ t('common.reset') }}</button></div>
        </form>

        <div class="zj-card">
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr><th>{{ t('activity.when') }}</th><th>{{ t('activity.who') }}</th><th v-if="branches.length > 1">{{ t('activity.branch') }}</th><th>{{ t('activity.what') }}</th><th /></tr></thead>
                    <tbody>
                        <template v-for="l in logs.data" :key="l.id">
                            <tr style="cursor:pointer" @click="toggle(l.id)">
                                <td style="white-space:nowrap">{{ l.at }}</td>
                                <td>{{ l.user || t('activity.system') }}</td>
                                <td v-if="branches.length > 1">{{ l.branch }}</td>
                                <td>
                                    {{ l.description }}
                                    <span v-if="l.sensitive" class="zj-badge is-warn" style="margin-left:6px">{{ t('activity.sensitive') }}</span>
                                    <span v-if="l.impersonated" class="zj-badge is-info" style="margin-left:6px">{{ t('activity.support') }}</span>
                                </td>
                                <td class="zj-muted">{{ open.has(l.id) ? '▴' : '▾' }}</td>
                            </tr>
                            <tr v-if="open.has(l.id)">
                                <td :colspan="branches.length > 1 ? 5 : 4" style="background:var(--panel2)">
                                    <div class="zj-muted" style="font-size:12.5px;margin-bottom:6px"><code>{{ l.action }}</code> · IP {{ l.ip || '—' }}</div>
                                    <table v-if="l.meta" class="zj-table" style="background:transparent">
                                        <tr v-for="(v, k) in l.meta" :key="k"><td style="width:220px;font-weight:700">{{ k }}</td><td><pre style="margin:0;white-space:pre-wrap;font:inherit">{{ pretty(v) }}</pre></td></tr>
                                    </table>
                                    <div v-else class="zj-muted">—</div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div v-if="!logs.data.length" class="zj-empty">
                <b>{{ Object.keys(filters || {}).length ? t('activity.noResults') : t('activity.empty') }}</b>
            </div>
        </div>
        <Pagination :links="logs.links" />
    </AppLayout>
</template>
