<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import { useI18n } from '@/composables/useI18n';
import { confirmAsync } from '@/composables/useConfirm';
import { cleanNumberInput, formatMoney, formatPlain } from '@/support/format';

/**
 * The rate book (Module 2). Rates are append-only: this page only ever ADDS a rate or decides a pending one.
 * Everything shown comes from the server as exact decimal strings.
 */
const props = defineProps({
    purities: Array, history: Object, filters: Object, branches: Array, branchId: [Number, null],
    can: Object, userId: Number, policy: Object, lastUpdated: [String, null], autoFetch: Object,
});
const { t, lang } = useI18n();
const money = (v, scale = 2) => formatMoney(v, { scale, lang: lang.value });
const label = (p) => (lang.value === 'en' ? p.label_en : p.label_bn);

// ---- today's rates: only active, configured purities get a tile
const tiles = computed(() => props.purities.filter((p) => p.is_active && p.configured));
const pendingAll = computed(() => props.purities.filter((p) => p.pending).map((p) => ({ purity: p, rate: p.pending })));

// ---- entering rates
const entry = useForm({ rates: {}, effective_at: '', source: 'manual', source_url: '', note: '', branch_id: '' });
const filledCount = computed(() => Object.values(entry.rates).filter((v) => v !== '' && v !== undefined).length);
function setRate(id, event) {
    const v = cleanNumberInput(event.target.value);
    event.target.value = v;
    entry.rates = { ...entry.rates, [id]: v };
}
function submitRates() {
    entry.transform((d) => ({ ...d, branch_id: d.branch_id || null, effective_at: d.effective_at || null }))
        .post(route('app.rates.store'), { preserveScroll: true, onSuccess: () => entry.reset() });
}

// ---- deciding
const rejecting = ref(null);
const reason = ref('');
function approve(r) { router.post(route('app.rates.approve', r.id), {}, { preserveScroll: true }); }
function startReject(r) { rejecting.value = r.id; reason.value = ''; }
function confirmReject(r) {
    router.post(route('app.rates.reject', r.id), { reason: reason.value }, { preserveScroll: true, onFinish: () => { rejecting.value = null; } });
}

// ---- history filters
const f = reactive({ purity: props.filters?.purity || '', status: props.filters?.status || '', branch: props.filters?.branch || '' });
function applyFilters() {
    const q = Object.fromEntries(Object.entries(f).filter(([, v]) => v !== ''));
    router.get(route('app.rates.index'), q, { preserveState: true, replace: true });
}

// ---- purities
const newPurity = useForm({ code: '', label_bn: '', label_en: '', metal: 'gold', fineness: '' });
const finenessEdit = reactive({});
function savePurity() { newPurity.post(route('app.purities.store'), { preserveScroll: true, onSuccess: () => newPurity.reset() }); }
function setFineness(p) {
    const v = finenessEdit[p.id];
    if (!v) return;
    router.patch(route('app.purities.update', p.id), { fineness: v }, { preserveScroll: true, onSuccess: () => { finenessEdit[p.id] = ''; } });
}
async function toggleActive(p) {
    if (p.is_active && !(await confirmAsync(t('purity.deactivate') + '? ' + p.code))) return;
    router.patch(route('app.purities.update', p.id), { is_active: !p.is_active }, { preserveScroll: true });
}

const arrow = (c) => (c?.direction === 'up' ? '▲' : c?.direction === 'down' ? '▼' : '•');
const tone = (c) => (c?.direction === 'up' ? 'var(--green2)' : c?.direction === 'down' ? 'var(--rose)' : 'var(--mut)');
const statusClass = (s) => ({ approved: 'is-good', pending: 'is-warn', rejected: 'is-bad' }[s] || '');
const policyText = computed(() => (props.policy.require_approval ? t('rates.policyApproval') : t('rates.policyOpen')));
const branchName = (id) => props.branches.find((b) => b.id === id)?.name;
const otherBranches = computed(() => props.branches.filter((b) => b.parent_shop_id));
</script>

<template>
    <Head :title="t('rates.title')" />
    <AppLayout :title="t('rates.title')">
        <div class="zj-pagehead">
            <div>
                <h1>{{ t('rates.title') }}</h1>
                <p>{{ t('rates.subtitle') }}</p>
            </div>
            <div class="zj-actions">
                <span class="zj-badge" :class="lastUpdated ? '' : 'is-warn'">{{ lastUpdated ? t('rates.lastUpdated', { when: lastUpdated }) : t('rates.neverUpdated') }}</span>
            </div>
        </div>

        <div class="zj-alert" style="margin-bottom:12px">{{ policyText }}</div>
        <div v-if="!autoFetch.enabled" class="zj-alert" style="margin-bottom:16px">{{ t('rates.autoOff') }}</div>

        <!-- branch view -->
        <div v-if="otherBranches.length" class="zj-row" style="margin-bottom:12px;align-items:center">
            <select class="zj-select" :value="branchId || ''" style="max-width:320px" @change="router.get(route('app.rates.index'), $event.target.value ? { branch: $event.target.value } : {}, { preserveState: true })">
                <option value="">{{ t('rates.scopeAll') }}</option>
                <option v-for="b in otherBranches" :key="b.id" :value="b.id">{{ t('rates.viewBranch') }}: {{ b.name }}</option>
            </select>
        </div>

        <!-- today's rates -->
        <div class="zj-card" style="margin-bottom:16px">
            <div class="zj-card-h">{{ t('rates.today') }}</div>
            <div class="zj-card-b">
                <div v-if="!tiles.length" class="zj-empty"><b>{{ t('rates.noRate') }}</b></div>
                <div v-else class="zj-grid cols-3">
                    <div v-for="p in tiles" :key="p.id" class="zj-card" style="box-shadow:none">
                        <div class="zj-card-b" style="padding:14px 16px">
                            <div style="display:flex;align-items:center;gap:8px">
                                <b>{{ label(p) }}</b><span class="zj-badge">{{ p.code }}</span>
                                <span v-if="p.pending" class="zj-badge is-warn" style="margin-left:auto">{{ t('rates.status.pending') }}</span>
                            </div>
                            <template v-if="p.current">
                                <div class="zj-stat-v" style="margin-top:6px">{{ money(p.current.rate_per_bhori, 0) }}<span class="zj-muted" style="font-size:12.5px;font-weight:600"> / {{ t('rates.perBhori') }}</span></div>
                                <div class="zj-stat-s">{{ money(p.current.per_gram) }} / {{ t('rates.perGram') }}</div>
                                <div v-if="p.current.change" class="zj-stat-s" :style="{ color: tone(p.current.change), fontWeight: 700 }">
                                    {{ arrow(p.current.change) }} {{ money(p.current.change.amount, 0) }} ({{ formatPlain(p.current.change.percent, { lang }) }}%)
                                </div>
                                <div class="zj-stat-s">{{ t('rates.effective') }}: {{ p.current.effective_at }}<span v-if="p.current.branch_id"> · {{ branchName(p.current.branch_id) }}</span></div>
                            </template>
                            <div v-else class="zj-muted" style="margin-top:8px">{{ t('rates.noRate') }}</div>
                            <div v-if="p.pending" class="zj-hint" style="margin-top:6px">{{ t('rates.notYetInForce') }}: {{ money(p.pending.rate_per_bhori, 0) }}</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- pending approvals -->
        <div v-if="pendingAll.length" class="zj-card" style="margin-bottom:16px;border-color:var(--orange)">
            <div class="zj-card-h">{{ t('rates.pendingTitle') }} <span class="zj-badge is-warn">{{ pendingAll.length }}</span></div>
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <tbody>
                        <tr v-for="x in pendingAll" :key="x.rate.id">
                            <td><b>{{ label(x.purity) }}</b> <span class="zj-badge">{{ x.purity.code }}</span></td>
                            <td class="r"><b>{{ money(x.rate.rate_per_bhori, 0) }}</b></td>
                            <td>
                                <span v-if="x.rate.change" :style="{ color: tone(x.rate.change), fontWeight: 700 }">{{ arrow(x.rate.change) }} {{ formatPlain(x.rate.change.percent, { lang }) }}%</span>
                                <div v-if="x.rate.alert" class="zj-badge is-bad" style="margin-top:4px">{{ t('rates.bigMove', { pct: formatPlain(x.rate.change.percent, { lang }) }) }}</div>
                            </td>
                            <td class="zj-muted">{{ t('rates.by') }}: {{ x.rate.created_by }}<br>{{ x.rate.effective_at }}</td>
                            <td style="text-align:right;white-space:nowrap">
                                <template v-if="can.approve">
                                    <span v-if="x.rate.created_by_id === userId" class="zj-hint">{{ t('rates.ownRate') }}</span>
                                    <template v-else-if="rejecting === x.rate.id">
                                        <input v-model="reason" :placeholder="t('rates.rejectReason')" style="width:200px;display:inline-block">
                                        <button type="button" class="zj-btn zj-btn--sm zj-btn--danger" @click="confirmReject(x.rate)">{{ t('rates.reject') }}</button>
                                    </template>
                                    <template v-else>
                                        <button type="button" class="zj-btn zj-btn--sm zj-btn--primary" @click="approve(x.rate)">{{ t('rates.approve') }}</button>
                                        <button type="button" class="zj-btn zj-btn--sm" @click="startReject(x.rate)">{{ t('rates.reject') }}</button>
                                    </template>
                                </template>
                                <span v-else class="zj-hint">{{ t('rates.notYetInForce') }}</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- enter rates -->
        <form v-if="can.update" class="zj-card" style="margin-bottom:16px" @submit.prevent="submitRates">
            <div class="zj-card-h">{{ t('rates.enter') }}</div>
            <div class="zj-card-b">
                <p class="zj-hint" style="margin:0 0 12px">{{ t('rates.enterHelp') }}</p>
                <div class="zj-grid cols-3">
                    <div v-for="p in tiles" :key="p.id" class="zj-field" style="margin:0">
                        <label>{{ label(p) }} ({{ p.code }}) · ৳ / {{ t('rates.perBhori') }}</label>
                        <input :value="entry.rates[p.id] || ''" inputmode="decimal" placeholder="0.00" @input="setRate(p.id, $event)">
                        <div v-if="entry.errors['rates.' + p.id]" class="zj-err">{{ entry.errors['rates.' + p.id] }}</div>
                    </div>
                </div>
                <div v-if="entry.errors.rates" class="zj-err">{{ entry.errors.rates }}</div>

                <div class="zj-row" style="margin-top:14px">
                    <div class="zj-field"><label>{{ t('rates.effectiveAt') }}</label><input v-model="entry.effective_at" type="datetime-local"><div v-if="entry.errors.effective_at" class="zj-err">{{ entry.errors.effective_at }}</div></div>
                    <div class="zj-field">
                        <label>{{ t('rates.sourceLabel') }}</label>
                        <select v-model="entry.source"><option value="manual">{{ t('rates.source.manual') }}</option><option value="bajus">{{ t('rates.source.bajus') }}</option></select>
                    </div>
                    <div class="zj-field"><label>{{ t('rates.sourceUrl') }}</label><input v-model="entry.source_url" type="url" placeholder="https://"><div v-if="entry.errors.source_url" class="zj-err">{{ entry.errors.source_url }}</div></div>
                </div>
                <div class="zj-row">
                    <div class="zj-field"><label>{{ t('rates.note') }}</label><input v-model="entry.note" maxlength="255"></div>
                    <div v-if="can.override && otherBranches.length" class="zj-field">
                        <label>{{ t('rates.scope') }}</label>
                        <select v-model="entry.branch_id">
                            <option value="">{{ t('rates.scopeAll') }}</option>
                            <option v-for="b in otherBranches" :key="b.id" :value="b.id">{{ t('rates.scopeBranch', { name: b.name }) }}</option>
                        </select>
                        <div v-if="entry.errors.branch_id" class="zj-err">{{ entry.errors.branch_id }}</div>
                    </div>
                </div>
                <button type="submit" class="zj-btn zj-btn--primary" :disabled="entry.processing || !filledCount">{{ entry.processing ? t('common.saving') : t('rates.submit') }}</button>
            </div>
        </form>

        <!-- history -->
        <div class="zj-card" style="margin-bottom:16px">
            <div class="zj-card-h">{{ t('rates.history') }}</div>
            <div class="zj-card-b" style="padding-bottom:0">
                <div class="zj-row">
                    <div class="zj-field"><select v-model="f.purity" @change="applyFilters"><option value="">{{ t('rates.allPurities') }}</option><option v-for="p in purities" :key="p.id" :value="p.id">{{ p.code }}</option></select></div>
                    <div class="zj-field"><select v-model="f.status" @change="applyFilters"><option value="">{{ t('rates.allStatus') }}</option><option v-for="s in ['pending', 'approved', 'rejected']" :key="s" :value="s">{{ t('rates.status.' + s) }}</option></select></div>
                </div>
            </div>
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr><th>{{ t('rates.effective') }}</th><th>{{ t('calc.purity') }}</th><th class="r">{{ t('rates.perBhori') }}</th><th>{{ t('rates.vsPrevious') }}</th><th>{{ t('rates.by') }}</th><th>{{ t('common.status') }}</th></tr></thead>
                    <tbody>
                        <tr v-for="r in history.data" :key="r.id">
                            <td style="white-space:nowrap">{{ r.effective_at }}<div v-if="r.branch" class="zj-hint">{{ r.branch }}</div></td>
                            <td>{{ r.purity.code }}</td>
                            <td class="r"><b>{{ money(r.rate_per_bhori) }}</b></td>
                            <td><span v-if="r.change" :style="{ color: tone(r.change), fontWeight: 700 }">{{ arrow(r.change) }} {{ money(r.change.amount, 0) }} ({{ formatPlain(r.change.percent, { lang }) }}%)</span></td>
                            <td>{{ r.created_by }}<div v-if="r.decided_by" class="zj-hint">{{ t('rates.decidedBy') }}: {{ r.decided_by }}</div></td>
                            <td><span class="zj-badge" :class="statusClass(r.status)">{{ t('rates.status.' + r.status) }}</span><div v-if="r.reject_reason" class="zj-hint">{{ r.reject_reason }}</div></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="!history.data.length" class="zj-empty"><b>{{ t('rates.noRate') }}</b></div>
        </div>
        <Pagination :links="history.links" />

        <!-- purities -->
        <div v-if="can.update" class="zj-card">
            <div class="zj-card-h">{{ t('purity.title') }}</div>
            <div class="zj-card-b">
                <p class="zj-hint" style="margin:0 0 12px">{{ t('purity.help') }}</p>
                <div class="zj-tablewrap">
                    <table class="zj-table">
                        <tbody>
                            <tr v-for="p in purities" :key="p.id">
                                <td><b>{{ label(p) }}</b> <span class="zj-badge">{{ p.code }}</span> <span v-if="!p.is_active" class="zj-badge">{{ t('purity.inactive') }}</span></td>
                                <td>{{ t('purity.fineness') }}: <b class="zj-num">{{ p.fineness ? formatPlain(p.fineness.replace(/0+$/, '').replace(/\.$/, ''), { lang }) : t('purity.notSet') }}</b></td>
                                <td>
                                    <div style="display:flex;gap:6px">
                                        <input v-model="finenessEdit[p.id]" inputmode="decimal" placeholder="0.916" style="max-width:130px" @input="finenessEdit[p.id] = cleanNumberInput($event.target.value)">
                                        <button type="button" class="zj-btn zj-btn--sm" :disabled="!finenessEdit[p.id]" @click="setFineness(p)">{{ t('common.save') }}</button>
                                    </div>
                                </td>
                                <td style="text-align:right"><button type="button" class="zj-btn zj-btn--sm" :disabled="!p.is_active && !p.configured" :title="!p.configured ? t('purity.needsFineness') : ''" @click="toggleActive(p)">{{ p.is_active ? t('purity.deactivate') : t('purity.activate') }}</button></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <div class="zj-hint" style="margin:6px 0 14px">{{ t('purity.finenessHelp') }}</div>

                <form class="zj-row" style="align-items:flex-end" @submit.prevent="savePurity">
                    <div class="zj-field"><label>{{ t('purity.code') }}</label><input v-model="newPurity.code" maxlength="20" required><div v-if="newPurity.errors.code" class="zj-err">{{ newPurity.errors.code }}</div></div>
                    <div class="zj-field"><label>{{ t('purity.labelBn') }}</label><input v-model="newPurity.label_bn" required></div>
                    <div class="zj-field"><label>{{ t('purity.labelEn') }}</label><input v-model="newPurity.label_en" required></div>
                    <div class="zj-field"><label>{{ t('purity.metal') }}</label><select v-model="newPurity.metal"><option value="gold">{{ t('purity.gold') }}</option><option value="silver">{{ t('purity.silver') }}</option></select></div>
                    <div class="zj-field"><label>{{ t('purity.fineness') }}</label><input v-model="newPurity.fineness" inputmode="decimal" placeholder="0.916" required @input="newPurity.fineness = cleanNumberInput($event.target.value)"><div v-if="newPurity.errors.fineness" class="zj-err">{{ newPurity.errors.fineness }}</div></div>
                    <div class="zj-field"><button type="submit" class="zj-btn" :disabled="newPurity.processing">{{ t('purity.add') }}</button></div>
                </form>
            </div>
        </div>
    </AppLayout>
</template>
