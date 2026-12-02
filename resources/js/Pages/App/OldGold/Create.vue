<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import OldGoldLines from '@/Components/oldgold/OldGoldLines.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput, formatMoney } from '@/support/format';

/**
 * Buy old gold from a customer. The browser never values anything: every change asks the server (debounced) and the
 * submit sends the value the user saw (expected_total) plus a client_uuid kept across a network error (never posts twice).
 */
const props = defineProps({ purities: Array, methods: Array, deductionPercent: String });
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`);

const lines = ref([]);
const payments = ref([{ method: 'cash', amount: '', reference: '' }]);
const party = ref(null);
const note = ref('');
const quote = ref(null);
const errors = ref({});
const notice = ref('');
const busy = reactive({ quote: false, submit: false });
let uuid = newUuid();

const customerQ = ref('');
const customers = ref([]);
async function findCustomer() {
    const q = customerQ.value.trim();
    if (!q) { customers.value = []; return; }
    try { customers.value = (await window.axios.get(route('app.pos.lookup'), { params: { customer: q } })).data.customers; } catch { notice.value = t('oldgold.error'); }
}

let timer = null;
let seq = 0;
async function requote() {
    if (!lines.value.length) { quote.value = null; errors.value = {}; return; }
    const mine = ++seq;
    busy.quote = true;
    try {
        const { data } = await window.axios.post(route('app.oldGold.quote'), { lines: lines.value });
        if (mine === seq) { quote.value = data; errors.value = {}; }
    } catch (e) {
        if (mine !== seq) return;
        quote.value = null;
        errors.value = e.response?.status === 422 ? e.response.data.errors || {} : { _: [t('oldgold.error')] };
    } finally { if (mine === seq) busy.quote = false; }
}
watch(lines, () => { clearTimeout(timer); timer = setTimeout(requote, 350); }, { deep: true });
onBeforeUnmount(() => clearTimeout(timer));

function numberField(p, event) {
    const cleaned = cleanNumberInput(event.target.value);
    if (cleaned !== event.target.value) event.target.value = cleaned;
    p.amount = cleaned;
}
function payFull(p) { if (quote.value) p.amount = quote.value.totals.total_value; }
const firstError = computed(() => Object.values(errors.value)[0]?.[0] || '');

async function submit() {
    if (!quote.value || busy.submit) return;
    busy.submit = true; notice.value = '';
    try {
        const { data } = await window.axios.post(route('app.oldGold.store'), {
            client_uuid: uuid, party_id: party.value?.id ?? null, lines: lines.value, note: note.value,
            payments: payments.value.filter((p) => p.amount !== ''), expected_total: quote.value.totals.total_value,
        });
        router.visit(data.url);
    } catch (e) {
        const s = e.response?.status;
        if (s === 409) {
            quote.value = e.response.data.quote;
            notice.value = t('oldgold.stale', { total: money(e.response.data.quote.totals.total_value) });
        } else if (s === 422) {
            errors.value = e.response.data.errors || {};
            uuid = newUuid();
        } else {
            notice.value = t('oldgold.error');
        }
    } finally { busy.submit = false; }
}
</script>

<template>
    <Head :title="t('oldgold.createTitle')" />
    <AppLayout :title="t('oldgold.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('oldgold.createTitle') }}</h1><p>{{ t('oldgold.subtitle') }}</p></div>
            <div class="zj-actions"><Link :href="route('app.oldGold.index')" class="zj-btn">{{ t('oldgold.back') }}</Link></div>
        </div>

        <section class="zj-card">
            <div class="zj-card-h">{{ t('oldgold.customer') }}</div>
            <div class="zj-card-b">
                <div v-if="party"><b>{{ party.name }}</b> <span class="zj-num zj-muted">{{ party.phone }}</span> <button type="button" class="zj-btn zj-btn--sm" @click="party = null">{{ t('oldgold.remove') }}</button></div>
                <template v-else>
                    <input v-model="customerQ" type="search" autocomplete="off" :placeholder="t('pos.customerSearch')" :aria-label="t('pos.customerSearch')" @input="findCustomer">
                    <ul v-if="customers.length" class="og-list"><li v-for="c in customers" :key="c.id"><button type="button" class="zj-btn zj-btn--sm" @click="party = c; customers = []; customerQ = ''">{{ c.name }} · <span class="zj-num">{{ c.phone }}</span></button></li></ul>
                </template>
                <p v-if="errors.party_id" class="zj-err">{{ errors.party_id[0] }}</p>
            </div>
        </section>

        <section class="zj-card">
            <div class="zj-card-h">{{ t('oldgold.lines') }}</div>
            <div class="zj-card-b">
                <OldGoldLines v-model="lines" :purities="purities" :deduction-percent="deductionPercent" :quote="quote" :errors="errors" />
                <p v-if="errors.lines" class="zj-err">{{ errors.lines[0] }}</p>
                <p v-if="busy.quote" class="zj-muted">{{ t('oldgold.valuing') }}</p>
            </div>
        </section>

        <section class="zj-card">
            <div class="zj-card-h">{{ t('oldgold.payments') }}</div>
            <div class="zj-card-b">
                <div v-for="(p, i) in payments" :key="i" class="og-row">
                    <select v-model="p.method" :aria-label="t('pos.method')"><option v-for="m in methods" :key="m" :value="m">{{ t(`oldgold.method.${m}`) }}</option></select>
                    <input :value="p.amount" inputmode="decimal" :placeholder="t('oldgold.amount')" :aria-label="t('oldgold.amount')" @input="numberField(p, $event)">
                    <button type="button" class="zj-btn zj-btn--sm" @click="payFull(p)">{{ t('oldgold.payFull') }}</button>
                    <input v-if="p.method !== 'cash'" v-model="p.reference" maxlength="120" :placeholder="t('oldgold.reference')" :aria-label="t('oldgold.reference')">
                </div>
                <button type="button" class="zj-btn zj-btn--sm" @click="payments.push({ method: 'cash', amount: '', reference: '' })">{{ t('oldgold.addPayment') }}</button>
                <p v-if="errors.payments" class="zj-err">{{ errors.payments[0] }}</p>
                <label class="zj-field">{{ t('oldgold.note') }}<input v-model="note" maxlength="500"></label>
                <p v-if="firstError && !errors.payments && !errors.party_id" class="zj-err">{{ firstError }}</p>
                <p v-if="notice" class="zj-alert is-warn" role="alert">{{ notice }}</p>
                <button type="button" class="zj-btn zj-btn--primary zj-btn--block" :disabled="!quote || busy.submit || busy.quote" @click="submit">{{ busy.submit ? t('oldgold.submitting') : t('oldgold.submit') }}</button>
            </div>
        </section>
    </AppLayout>
</template>

<style scoped>
.og-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin-bottom: 8px; }
.og-row input, .og-row select { flex: 1 1 120px; min-width: 0; }
.og-list { list-style: none; padding: 0; display: grid; gap: 6px; }
</style>
