<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import Sheet from '@/Components/Sheet.vue';
import Pagination from '@/Components/Pagination.vue';
import PartyForm from '@/Components/parties/PartyForm.vue';
import { useFlashToast } from '@/Components/parties/useFlashToast';
import { useI18n } from '@/composables/useI18n';
import { confirmAsync } from '@/composables/useConfirm';
import { formatPlain } from '@/support/format';
import { telHref } from '@/support/parties';

/**
 * The shared list for customers and suppliers: search, status filter, a table on wide screens and cards on phones,
 * add / edit in a sheet, activate / deactivate and (only where the server says it is allowed) delete.
 */
const props = defineProps({
    role: { type: String, required: true }, // 'customer' | 'supplier'
    parties: { type: Object, required: true },
    filters: { type: Object, required: true },
    can: { type: Object, required: true },
    duplicates: { type: Object, default: null },
});
const { t, lang } = useI18n();
useFlashToast();

const base = computed(() => (props.role === 'supplier' ? 'app.suppliers' : 'app.customers'));
const ns = computed(() => (props.role === 'supplier' ? 'suppliers' : 'customers'));
const num = (v) => formatPlain(v, { lang: lang.value });

// ---- filters
const f = reactive({ q: props.filters.q || '', status: props.filters.status || 'active' });
const loading = ref(false);
let timer = null;
function apply() {
    const query = {};
    if (f.q.trim() !== '') query.q = f.q.trim();
    if (f.status !== 'active') query.status = f.status;
    router.get(route(`${base.value}.index`), query, {
        preserveState: true, preserveScroll: true, replace: true,
        onStart: () => { loading.value = true; }, onFinish: () => { loading.value = false; },
    });
}
watch(() => f.q, () => { clearTimeout(timer); timer = setTimeout(apply, 300); });
onBeforeUnmount(() => clearTimeout(timer));
function clearFilters() { f.q = ''; f.status = 'active'; clearTimeout(timer); apply(); }
const filtered = computed(() => f.q.trim() !== '' || f.status !== 'active');

// ---- add / edit
const open = ref(false);
const editing = ref(null);
function add() { editing.value = null; open.value = true; }
function edit(p) { editing.value = p; open.value = true; }

// ---- row actions
const busy = ref(null);
async function toggle(p) {
    const message = p.is_active
        ? t('parties.deactivateConfirm', { name: p.name }) + (p.is_customer && p.is_supplier ? '\n' + t('parties.deactivateBoth') : '')
        : t('parties.activateConfirm', { name: p.name });
    if (!(await confirmAsync(message))) return;
    busy.value = p.id;
    router.patch(route(`${base.value}.toggle`, p.id), { is_active: !p.is_active }, { preserveScroll: true, onFinish: () => { busy.value = null; } });
}
async function remove(p) {
    if (!(await confirmAsync(t('parties.deleteConfirm', { name: p.name })))) return;
    busy.value = p.id;
    router.delete(route(`${base.value}.destroy`, p.id), { preserveScroll: true, onFinish: () => { busy.value = null; } });
}
</script>

<template>
    <div class="zj-pagehead">
        <div>
            <h1>{{ t(`${ns}.title`) }}</h1>
            <p>{{ t(`${ns}.subtitle`) }}</p>
        </div>
        <div v-if="can.manage" class="zj-actions">
            <button type="button" class="zj-btn zj-btn--primary" @click="add">{{ t(`${ns}.add`) }}</button>
        </div>
    </div>

    <form class="zj-card zj-card-b pl-filters" role="search" @submit.prevent="apply">
        <label class="zj-sr" for="pl-q">{{ t('parties.search') }}</label>
        <input id="pl-q" v-model="f.q" type="search" :placeholder="t('parties.search')" autocomplete="off">
        <label class="zj-sr" for="pl-status">{{ t('parties.statusFilter') }}</label>
        <select id="pl-status" v-model="f.status" @change="apply">
            <option v-for="s in ['active', 'inactive', 'all']" :key="s" :value="s">{{ t('parties.status.' + s) }}</option>
        </select>
    </form>

    <div class="zj-card" :class="{ 'pl-loading': loading }" :aria-busy="loading">
        <!-- desktop: table -->
        <div v-if="parties.data.length" class="zj-tablewrap pl-table">
            <table class="zj-table">
                <thead>
                    <tr>
                        <th>{{ t('parties.name') }}</th><th>{{ t('parties.phone') }}</th><th>{{ t('parties.area') }}</th>
                        <th>{{ t('parties.roles') }}</th><th>{{ t('common.status') }}</th><th v-if="role === 'customer' || can.manage" />
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="p in parties.data" :key="p.id" :style="{ opacity: p.is_active ? 1 : .65 }">
                        <td>
                            <Link v-if="role === 'customer'" :href="route('app.customers.show', p.id)"><b>{{ p.name }}</b></Link>
                            <b v-else>{{ p.name }}</b>
                            <div v-if="p.name_en" class="zj-hint">{{ p.name_en }}</div>
                        </td>
                        <td class="zj-num"><a v-if="telHref(p.phone)" :href="telHref(p.phone)">{{ num(p.phone) }}</a><span v-else class="zj-muted">—</span></td>
                        <td>{{ p.area || '—' }}</td>
                        <td>
                            <span v-if="p.is_customer" class="zj-badge is-good">{{ t('parties.role.customer') }}</span>
                            <span v-if="p.is_supplier" class="zj-badge is-info">{{ t('parties.role.supplier') }}</span>
                            <span v-if="p.is_karigar" class="zj-badge is-warn">{{ t('parties.role.karigar') }}</span>
                        </td>
                        <td><span class="zj-badge" :class="p.is_active ? 'is-good' : ''">{{ p.is_active ? t('parties.status.active') : t('parties.status.inactive') }}</span></td>
                        <td style="text-align:right;white-space:nowrap">
                            <Link v-if="role === 'customer'" :href="route('app.customers.show', p.id)" class="zj-btn zj-btn--sm">{{ t('parties.view') }}</Link>
                            <template v-if="can.manage">
                                <button type="button" class="zj-btn zj-btn--sm" @click="edit(p)">{{ t('common.edit') }}</button>
                                <button type="button" class="zj-btn zj-btn--sm" :disabled="busy === p.id" @click="toggle(p)">{{ p.is_active ? t('parties.deactivate') : t('parties.activate') }}</button>
                                <button v-if="p.can_delete" type="button" class="zj-btn zj-btn--sm zj-btn--danger" :disabled="busy === p.id" @click="remove(p)">{{ t('parties.delete') }}</button>
                            </template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- phone / tablet: cards -->
        <ul v-if="parties.data.length" class="pl-cards">
            <li v-for="p in parties.data" :key="p.id" :style="{ opacity: p.is_active ? 1 : .65 }">
                <div class="pl-card-top">
                    <div class="pl-card-name">
                        <Link v-if="role === 'customer'" :href="route('app.customers.show', p.id)"><b>{{ p.name }}</b></Link>
                        <b v-else>{{ p.name }}</b>
                        <div v-if="p.name_en" class="zj-hint">{{ p.name_en }}</div>
                    </div>
                    <span class="zj-badge" :class="p.is_active ? 'is-good' : ''">{{ p.is_active ? t('parties.status.active') : t('parties.status.inactive') }}</span>
                </div>
                <div v-if="p.phone" class="zj-num"><a :href="telHref(p.phone)">{{ num(p.phone) }}</a></div>
                <div v-if="p.area" class="zj-muted">{{ p.area }}</div>
                <div class="pl-badges">
                    <span v-if="p.is_customer" class="zj-badge is-good">{{ t('parties.role.customer') }}</span>
                    <span v-if="p.is_supplier" class="zj-badge is-info">{{ t('parties.role.supplier') }}</span>
                    <span v-if="p.is_karigar" class="zj-badge is-warn">{{ t('parties.role.karigar') }}</span>
                </div>
                <div class="pl-card-actions">
                    <Link v-if="role === 'customer'" :href="route('app.customers.show', p.id)" class="zj-btn zj-btn--sm">{{ t('parties.view') }}</Link>
                    <template v-if="can.manage">
                        <button type="button" class="zj-btn zj-btn--sm" @click="edit(p)">{{ t('common.edit') }}</button>
                        <button type="button" class="zj-btn zj-btn--sm" :disabled="busy === p.id" @click="toggle(p)">{{ p.is_active ? t('parties.deactivate') : t('parties.activate') }}</button>
                        <button v-if="p.can_delete" type="button" class="zj-btn zj-btn--sm zj-btn--danger" :disabled="busy === p.id" @click="remove(p)">{{ t('parties.delete') }}</button>
                    </template>
                </div>
            </li>
        </ul>

        <!-- empty states -->
        <div v-if="!parties.data.length && filtered" class="zj-empty">
            <b>{{ t('parties.noResults') }}</b>
            <button type="button" class="zj-btn zj-btn--sm" @click="clearFilters">{{ t('parties.clearFilters') }}</button>
        </div>
        <div v-else-if="!parties.data.length" class="zj-empty">
            <b>{{ t(`${ns}.empty`) }}</b>
            <button v-if="can.manage" type="button" class="zj-btn zj-btn--primary" style="margin-top:8px" @click="add">{{ t(`${ns}.add`) }}</button>
        </div>
    </div>

    <div v-if="parties.data.length" class="zj-hint" style="margin:8px 2px">{{ t('parties.count', { from: num(parties.from), to: num(parties.to), total: num(parties.total) }) }}</div>
    <Pagination :links="parties.links" />

    <Sheet v-model="open" :title="editing ? t(`${ns}.edit`) : t(`${ns}.add`)" wide>
        <PartyForm :role="role" :party="editing" :duplicates="duplicates" @saved="open = false" @cancel="open = false" />
    </Sheet>
</template>

<style scoped>
.pl-filters { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 14px; align-items: center; }
.pl-filters input { flex: 1 1 220px; min-width: 0; }
.pl-filters select { flex: 0 1 180px; min-width: 0; width: auto; }
.pl-loading { opacity: .6; transition: opacity .12s ease; }
.pl-cards { list-style: none; margin: 0; padding: 0; }
.pl-cards li { padding: 14px 16px; border-bottom: 1px solid var(--line); display: grid; gap: 4px; min-width: 0; overflow-wrap: anywhere; }
.pl-cards li:last-child { border-bottom: 0; }
.pl-card-top { display: flex; gap: 10px; justify-content: space-between; align-items: flex-start; }
.pl-card-name { min-width: 0; }
.pl-badges { display: flex; gap: 6px; flex-wrap: wrap; }
.pl-card-actions { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 6px; }
.pl-table { display: none; }
@media (min-width: 1024px) {
  .pl-table { display: block; }
  .pl-cards { display: none; }
}
</style>
