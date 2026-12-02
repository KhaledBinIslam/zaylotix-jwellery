<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import { useI18n } from '@/composables/useI18n';
import { usePermissions } from '@/composables/usePermissions';
import { formatGrams, formatMoney, formatPlain } from '@/support/format';
import { fetchWithSessionRetry } from '@/support/fetchWithSessionRetry';
import { renderMessage, waLink as buildWaLink } from '@/support/halkhataMessage';

/**
 * Halkhata / CRM. Every figure is an exact string from the server (the ledger). Messages are produced from an
 * editable template; NOTHING is sent automatically — the user opens a wa.me link, copies the text, or (with
 * messages.send and connected credentials) explicitly confirms an API send. Every action is recorded server-side.
 */
const props = defineProps({
    dues: { type: Array, default: () => [] },
    duesPage: { type: Object, default: null },
    duesTotals: { type: Object, default: null },
    occasions: { type: Array, default: () => [] },
    templates: Object,
    customTemplates: { type: Array, default: () => [] },
    shopName: Object,
    recent: { type: Array, default: () => [] },
    api: Object,
    filters: { type: Object, default: () => ({}) },
    branches: { type: Array, default: () => [] },
    today: String,
});
const { t, lang } = useI18n();
const { isOwner } = usePermissions();
const money = (v) => formatMoney(v, { lang: lang.value });
const grams = (v) => formatGrams(v, { lang: lang.value });
const plain = (v) => formatPlain(v, { lang: lang.value });
const isZero = (v) => !/[1-9]/.test(String(v));

const tab = ref('dues');
const f = reactive({ min_due: props.filters.min_due || '', sort: props.filters.sort || 'amount', branch: props.filters.branch ?? '', q: props.filters.q || '' });
const query = (page) => ({ min_due: f.min_due || undefined, sort: f.sort, branch: f.branch === '' ? undefined : f.branch, q: f.q || undefined, page: page > 1 ? page : undefined });
const applyFilters = () => router.get(route('app.halkhata.index'), query(1), { preserveState: true, replace: true });
const goPage = (page) => { selected.value = []; router.get(route('app.halkhata.index'), query(page), { preserveState: true, preserveScroll: true }); };

// ---- selection and the composer (one composer, used for dues and for occasions)
const selected = ref([]);
const allSelected = computed(() => props.dues.length > 0 && selected.value.length === props.dues.length);
const toggleAll = () => { selected.value = allSelected.value ? [] : props.dues.map((r) => r.party_id); };

const composer = reactive({ open: false, purpose: 'reminder', rows: [], key: 'default', text: '', msgLang: lang.value === 'en' ? 'en' : 'bn', confirm: false });
const defaultText = () => props.templates?.[composer.purpose]?.[composer.msgLang] || '';
function loadTemplate() {
    if (composer.key === 'default') composer.text = defaultText();
    else {
        const c = props.customTemplates.find((x) => x.key === composer.key);
        if (c) composer.text = c.message || '';
    }
}
function openComposer(purpose, rows) {
    Object.assign(composer, { open: true, purpose, rows, key: 'default', confirm: false });
    loadTemplate();
}
watch(() => composer.msgLang, () => { if (composer.key === 'default') loadTemplate(); });
const sourceText = () => (composer.key === 'default' ? defaultText() : (props.customTemplates.find((x) => x.key === composer.key)?.message || ''));
const templateKey = computed(() => (composer.text === sourceText() ? composer.key : 'edited'));

const render = (row) => renderMessage(composer.text, { name: row.name, due: row.due_text?.[composer.msgLang], shop: props.shopName?.[composer.msgLang] });
const waLink = (row) => buildWaLink(row.wa_phone, render(row));

const copiedId = ref(null);
const recordError = ref('');
async function record(row, channel) {
    recordError.value = '';
    const token = typeof document !== 'undefined' ? document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') : '';
    try {
        const res = await fetchWithSessionRetry(route('app.halkhata.message'), {
            method: 'POST',
            keepalive: true,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': token || '' },
            body: JSON.stringify({ party_id: row.party_id, purpose: composer.purpose, channel, template_key: templateKey.value, template: composer.text, lang: composer.msgLang }),
        });
        if (!res.ok) throw new Error(String(res.status));
        const data = await res.json();
        row.last_message = data.last_message;
    } catch {
        recordError.value = t('halkhata.err.record');
    }
}
async function copy(row) {
    try { await navigator.clipboard.writeText(render(row)); } catch { /* the text stays visible to copy by hand */ }
    copiedId.value = row.party_id;
    record(row, 'copied');
}
function sendApi() {
    router.post(route('app.halkhata.send'), {
        party_ids: composer.rows.map((r) => r.party_id), purpose: composer.purpose, template_key: templateKey.value,
        template: composer.text, lang: composer.msgLang, confirm: composer.confirm,
    }, { preserveScroll: true, onSuccess: () => { composer.open = false; } });
}

const lastLabel = (m) => (m ? `${plain(m.at)} · ${t('halkhata.channel.' + m.channel)}` : t('halkhata.never'));
const when = (o) => (o.days_until === 0 ? t('halkhata.occasion.today') : t('halkhata.occasion.inDays', { n: plain(String(o.days_until)) }));
const selectedRows = computed(() => props.dues.filter((r) => selected.value.includes(r.party_id)));
</script>

<template>
    <Head :title="t('halkhata.title')" />
    <AppLayout :title="t('halkhata.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('halkhata.title') }}</h1><p>{{ t('halkhata.subtitle') }}</p></div>
            <Link v-if="isOwner" class="zj-btn zj-btn--sm" :href="route('app.whatsappCredential.index')">{{ t('halkhata.whatsappSettings') }}</Link>
        </div>

        <p v-if="!api.available" class="zj-muted hk-note">{{ t('halkhata.api.notConnected') }}</p>

        <div class="hk-tabs" role="tablist">
            <button v-for="k in ['dues', 'occasions', 'log']" :key="k" type="button" role="tab" class="zj-btn zj-btn--sm" :class="{ 'zj-btn--primary': tab === k }" :aria-selected="tab === k" @click="tab = k">{{ t('halkhata.tab.' + k) }}</button>
        </div>

        <!-- dues -->
        <section v-if="tab === 'dues'">
            <form class="zj-card zj-card-b hk-filters" @submit.prevent="applyFilters">
                <label>{{ t('halkhata.search') }}<input v-model="f.q" class="zj-field" type="search" maxlength="100" autocomplete="off"></label>
                <label>{{ t('halkhata.minDue') }}<input v-model="f.min_due" class="zj-field" inputmode="decimal"></label>
                <label>{{ t('halkhata.sort') }}
                    <select v-model="f.sort" class="zj-select"><option value="amount">{{ t('halkhata.sort.amount') }}</option><option value="age">{{ t('halkhata.sort.age') }}</option></select>
                </label>
                <label v-if="branches.length">{{ t('halkhata.branch') }}
                    <select v-model="f.branch" class="zj-select"><option value="">{{ t('halkhata.allBranches') }}</option><option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}</option></select>
                </label>
                <button class="zj-btn" type="submit">{{ t('halkhata.show') }}</button>
            </form>

            <div v-if="!dues.length" class="zj-empty">{{ t('halkhata.emptyDues') }}</div>
            <template v-else>
                <div class="hk-actions">
                    <button type="button" class="zj-btn zj-btn--primary" :disabled="!selected.length" @click="openComposer('reminder', selectedRows)">{{ t('halkhata.prepare', { n: plain(String(selected.length)) }) }}</button>
                </div>
                <div class="zj-tablewrap"><table class="zj-table">
                    <thead><tr>
                        <th><input type="checkbox" :checked="allSelected" :aria-label="t('halkhata.selectAll')" @change="toggleAll"></th>
                        <th>{{ t('halkhata.customer') }}</th><th class="r">{{ t('halkhata.moneyDue') }}</th><th class="r">{{ t('halkhata.goldDue') }}</th>
                        <th class="r">{{ t('halkhata.age') }}</th><th>{{ t('halkhata.lastReminded') }}</th>
                    </tr></thead>
                    <tbody>
                        <tr v-for="r in dues" :key="r.party_id">
                            <td><input v-model="selected" type="checkbox" :value="r.party_id" :aria-label="t('halkhata.select')"></td>
                            <td><Link :href="route('app.ledger.show', r.party_id)"><b>{{ r.name }}</b></Link><div class="zj-muted">{{ r.phone || '—' }}<span v-if="!r.wa_phone"> · {{ t('halkhata.noPhone') }}</span></div></td>
                            <td class="r zj-num">{{ money(r.money_due) }}</td>
                            <td class="r zj-num">{{ isZero(r.gold_due_fine) ? '—' : grams(r.gold_due_fine) }}</td>
                            <td class="r zj-num">{{ t('halkhata.days', { n: plain(String(r.age_days)) }) }}</td>
                            <td class="zj-muted">{{ lastLabel(r.last_message) }}</td>
                        </tr>
                    </tbody>
                </table></div>
                <p v-if="duesTotals" class="zj-muted hk-note">{{ t('halkhata.totals', { n: plain(String(duesTotals.count)), money: money(duesTotals.money_due) }) }}<template v-if="!isZero(duesTotals.gold_due_fine)"> · {{ grams(duesTotals.gold_due_fine) }}</template></p>
                <nav v-if="duesPage && duesPage.last_page > 1" class="hk-actions" aria-label="pages">
                    <button type="button" class="zj-btn zj-btn--sm" :disabled="duesPage.current_page <= 1" @click="goPage(duesPage.current_page - 1)">{{ t('halkhata.prev') }}</button>
                    <span class="zj-muted zj-num">{{ t('halkhata.pageOf', { from: plain(String(duesPage.from)), to: plain(String(duesPage.to)), total: plain(String(duesPage.total)) }) }}</span>
                    <button type="button" class="zj-btn zj-btn--sm" :disabled="duesPage.current_page >= duesPage.last_page" @click="goPage(duesPage.current_page + 1)">{{ t('halkhata.next') }}</button>
                </nav>
            </template>
        </section>

        <!-- occasions -->
        <section v-else-if="tab === 'occasions'">
            <div v-if="!occasions.length" class="zj-empty">{{ t('halkhata.emptyOccasions') }}</div>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('halkhata.customer') }}</th><th>{{ t('halkhata.col.purpose') }}</th><th>{{ t('halkhata.occasion.when') }}</th><th>{{ t('halkhata.lastReminded') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="o in occasions" :key="o.party_id + o.kind">
                        <td><b>{{ o.name }}</b><div class="zj-muted">{{ o.phone || '—' }}<span v-if="!o.wa_phone"> · {{ t('halkhata.noPhone') }}</span></div></td>
                        <td>{{ t('halkhata.occasion.' + o.kind) }}</td>
                        <td class="zj-num">{{ plain(o.next_date) }} · {{ when(o) }}</td>
                        <td class="zj-muted">{{ lastLabel(o.last_message) }}</td>
                        <td><button type="button" class="zj-btn zj-btn--sm" @click="openComposer(o.kind, [o])">{{ t('halkhata.greet') }}</button></td>
                    </tr>
                </tbody>
            </table></div>
        </section>

        <!-- log -->
        <section v-else>
            <div v-if="!recent.length" class="zj-empty">{{ t('halkhata.emptyLog') }}</div>
            <div v-else class="zj-tablewrap"><table class="zj-table">
                <thead><tr><th>{{ t('halkhata.col.at') }}</th><th>{{ t('halkhata.customer') }}</th><th>{{ t('halkhata.col.purpose') }}</th><th>{{ t('halkhata.col.channel') }}</th><th>{{ t('halkhata.col.status') }}</th><th>{{ t('halkhata.col.by') }}</th></tr></thead>
                <tbody>
                    <tr v-for="m in recent" :key="m.id">
                        <td class="zj-num">{{ plain(m.at) }}</td><td>{{ m.party || '—' }}</td><td>{{ t('halkhata.purpose.' + m.purpose) }}</td>
                        <td>{{ t('halkhata.channel.' + m.channel) }}</td>
                        <td>{{ t('halkhata.status.' + m.status) }}<div v-if="m.error" class="zj-muted">{{ m.error }}</div></td>
                        <td>{{ m.by || '—' }}</td>
                    </tr>
                </tbody>
            </table></div>
        </section>

        <Sheet v-model="composer.open" :title="t('halkhata.purpose.' + composer.purpose)" wide>
            <div class="hk-compose">
                <label>{{ t('halkhata.template') }}
                    <select v-model="composer.key" class="zj-select" @change="loadTemplate">
                        <option value="default">{{ t('halkhata.template.default') }}</option>
                        <option v-for="c in customTemplates" :key="c.key" :value="c.key">{{ c.label }}</option>
                    </select>
                </label>
                <label>{{ t('halkhata.msgLang') }}
                    <select v-model="composer.msgLang" class="zj-select"><option value="bn">বাংলা</option><option value="en">English</option></select>
                </label>
                <label>{{ t('halkhata.message') }}<span v-if="templateKey === 'edited'" class="zj-muted"> · {{ t('halkhata.template.edited') }}</span>
                    <textarea v-model="composer.text" class="zj-field" rows="4" maxlength="1000"></textarea>
                </label>
                <p class="zj-muted">{{ t('halkhata.placeholders') }}</p>
                <p class="zj-muted">{{ t('halkhata.waHint') }}</p>
                <div v-if="recordError" class="zj-alert" role="alert">{{ recordError }}</div>

                <div v-for="r in composer.rows" :key="r.party_id" class="zj-card zj-card-b hk-msg">
                    <b>{{ r.name }}</b> <span class="zj-muted">{{ r.phone || t('halkhata.noPhone') }}</span>
                    <p class="hk-text">{{ render(r) }}</p>
                    <div class="hk-row">
                        <a v-if="waLink(r)" class="zj-btn zj-btn--sm zj-btn--primary" :href="waLink(r)" target="_blank" rel="noopener noreferrer" @click="record(r, 'wa_link')">{{ t('halkhata.openWa') }}</a>
                        <button type="button" class="zj-btn zj-btn--sm" @click="copy(r)">{{ copiedId === r.party_id ? t('halkhata.copied') : t('halkhata.copy') }}</button>
                        <span class="zj-muted">{{ t('halkhata.lastReminded') }}: {{ lastLabel(r.last_message) }}</span>
                    </div>
                </div>

                <div v-if="api.can_send" class="zj-card zj-card-b hk-api">
                    <b>{{ t('halkhata.api.title') }}</b>
                    <p class="zj-alert">{{ t('halkhata.api.warning') }}</p>
                    <label class="hk-row"><input v-model="composer.confirm" type="checkbox"> {{ t('halkhata.api.confirm', { n: plain(String(composer.rows.length)) }) }}</label>
                    <button type="button" class="zj-btn" :disabled="!composer.confirm" @click="sendApi">{{ t('halkhata.api.send') }}</button>
                </div>
            </div>
        </Sheet>
    </AppLayout>
</template>

<style scoped>
.hk-note { margin: 0 0 12px; }
.hk-tabs { display: flex; gap: 8px; flex-wrap: wrap; margin-bottom: 14px; }
.hk-filters { display: flex; gap: 10px; flex-wrap: wrap; align-items: end; margin-bottom: 14px; }
.hk-actions { margin-bottom: 10px; }
.hk-compose { display: flex; flex-direction: column; gap: 10px; }
.hk-msg { display: flex; flex-direction: column; gap: 6px; }
.hk-text { white-space: pre-wrap; margin: 0; }
.hk-row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
.hk-api { display: flex; flex-direction: column; gap: 8px; }
.r { text-align: right; }
</style>
