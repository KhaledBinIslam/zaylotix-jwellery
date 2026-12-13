<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import ProductThumb from '@/Components/ui/ProductThumb.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import OldGoldLines from '@/Components/oldgold/OldGoldLines.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput, formatGrams, formatMoney } from '@/support/format';

/**
 * The sell screen. The browser NEVER prices or adds money: every change to the cart or the payments asks the server for a
 * quote (debounced), and the due shown is the server's. Submitting sends a fresh client_uuid (a double tap or a retry
 * after a dropped connection can never post twice) and the total the cashier saw (expected_total); if a rate or price
 * changed meanwhile the server answers 409 with the fresh quote, which is shown for review.
 * A keyboard-wedge barcode scanner simply types into the search box and presses Enter.
 */
const props = defineProps({ methods: Array, rates: Array, can: Object, oldGold: { type: Object, default: null }, ornaments: { type: Boolean, default: false } });
const { t, lang } = useI18n();
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });

const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`);

// ---------------------------------------------------------------- cart
const cart = ref([]); // [{ id, tag_no, name, purity, net_weight, discount: '', rate: '' }]
const search = ref('');
const matches = ref([]);
const searched = ref(false);
const party = ref(null);
const payments = ref([{ method: 'cash', amount: '', reference: '' }]);
const oldLines = ref([]); // old gold taken in exchange (Module 5); valued only by the server
const quote = ref(null);
const errors = ref({});
const notice = ref('');
const busy = reactive({ quote: false, submit: false });
let uuid = newUuid();

async function find() {
    const q = search.value.trim();
    if (!q) return;
    try {
        const { data } = await window.axios.get(route('app.pos.lookup'), { params: { q } });
        searched.value = true;
        matches.value = data.items;
        if (data.exact && data.items.length === 1) { add(data.items[0]); }
    } catch { notice.value = t('pos.error'); }
}
function add(item) {
    if (!cart.value.some((l) => l.id === item.id)) cart.value.push({ ...item, discount: '', rate: '' });
    search.value = ''; matches.value = []; searched.value = false;
}
function remove(i) { cart.value.splice(i, 1); }

// ---------------------------------------------------------------- ornaments (sold by the piece; only with the feature)
const ornCart = ref([]); // [{ id, code, name, available, quantity: '1', discount: '', price: '' }]
const ornSearch = ref('');
const ornMatches = ref([]);
const ornSearched = ref(false);
async function findOrnament() {
    const q = ornSearch.value.trim();
    if (!q) return;
    try {
        const { data } = await window.axios.get(route('app.ornaments.lookup'), { params: { q } });
        ornSearched.value = true;
        ornMatches.value = data.products.filter((p) => p.quantity > 0);
        if (data.exact && ornMatches.value.length === 1) { addOrnament(ornMatches.value[0]); }
    } catch { notice.value = t('pos.error'); }
}
function addOrnament(p) {
    if (!ornCart.value.some((l) => l.id === p.id)) ornCart.value.push({ id: p.id, code: p.code, name: p.name, available: p.quantity, quantity: '1', discount: '', price: '' });
    ornSearch.value = ''; ornMatches.value = []; ornSearched.value = false;
}
function removeOrnament(i) { ornCart.value.splice(i, 1); }
function wholeNumber(target, key, event) {
    const cleaned = cleanNumberInput(event.target.value).replace(/[^0-9]/g, '');
    if (cleaned !== event.target.value) event.target.value = cleaned;
    target[key] = cleaned;
}
const ornLineOf = (id) => quote.value?.ornament_lines?.find((l) => l.product_id === id) || null;
const ornErr = (i) => { const e = errors.value; return (e[`ornaments.${i}`] || e[`ornaments.${i}.quantity`] || e[`ornaments.${i}.discount`] || e[`ornaments.${i}.price`] || [])[0] || ''; };
function numberField(target, key, event) {
    const cleaned = cleanNumberInput(event.target.value);
    if (cleaned !== event.target.value) event.target.value = cleaned;
    target[key] = cleaned;
}

// ---------------------------------------------------------------- customer
const customerQ = ref('');
const customers = ref([]);
async function findCustomer() {
    const q = customerQ.value.trim();
    if (!q) { customers.value = []; return; }
    try { customers.value = (await window.axios.get(route('app.pos.lookup'), { params: { customer: q } })).data.customers; } catch { notice.value = t('pos.error'); }
}
function pickCustomer(c) { party.value = c; customers.value = []; customerQ.value = ''; }

// ---------------------------------------------------------------- quote (server only, debounced)
const payload = () => ({
    items: cart.value.map((l) => ({ item_id: l.id, discount: props.can.discount ? l.discount : '', rate: props.can.discount ? l.rate : '' })),
    ...(ornCart.value.length ? { ornaments: ornCart.value.map((l) => ({ product_id: l.id, quantity: l.quantity, discount: props.can.discount ? l.discount : '', price: props.can.discount ? l.price : '' })) } : {}),
    payments: payments.value.filter((p) => p.amount !== ''),
    ...(oldLines.value.length ? { old_gold: { lines: oldLines.value } } : {}),
});
let timer = null;
let seq = 0;
async function requote() {
    if (!cart.value.length && !ornCart.value.length) { quote.value = null; errors.value = {}; return; }
    const mine = ++seq;
    busy.quote = true;
    try {
        const { data } = await window.axios.post(route('app.pos.quote'), payload());
        if (mine !== seq) return;
        quote.value = data; errors.value = {};
    } catch (e) {
        if (mine !== seq) return;
        quote.value = null;
        errors.value = e.response?.status === 422 ? e.response.data.errors || {} : { _: [t('pos.error')] };
    } finally { if (mine === seq) busy.quote = false; }
}
watch([cart, ornCart, payments, oldLines], () => { clearTimeout(timer); timer = setTimeout(requote, 350); }, { deep: true });
onBeforeUnmount(() => clearTimeout(timer));

const totals = computed(() => quote.value?.totals || null);
const lineOf = (id) => quote.value?.lines.find((l) => l.item_id === id) || null;
const hasDue = computed(() => totals.value && /[1-9]/.test(totals.value.due_total));
const blocker = computed(() => {
    if (!totals.value) return '';
    if (totals.value.overpaid) return t('pos.overpaid');
    if (hasDue.value && !props.can.credit) return t('pos.noCredit');
    if (hasDue.value && !party.value) return t('pos.dueNeedsCustomer');
    return '';
});
function payFull(p) { if (totals.value) { p.amount = totals.value.grand_total; } }
const firstError = computed(() => Object.values(errors.value)[0]?.[0] || '');

// ---------------------------------------------------------------- submit
async function submit() {
    if (!totals.value || blocker.value || busy.submit) return;
    busy.submit = true; notice.value = '';
    try {
        const { data } = await window.axios.post(route('app.pos.issue'), { ...payload(), client_uuid: uuid, party_id: party.value?.id ?? null, expected_total: totals.value.grand_total });
        router.visit(data.url);
    } catch (e) {
        const s = e.response?.status;
        if (s === 409) {
            quote.value = { ...e.response.data.quote, totals: { ...e.response.data.quote.totals, paid_total: totals.value.paid_total, due_total: totals.value.due_total } };
            notice.value = t('pos.stale', { total: money(e.response.data.quote.totals.grand_total) });
            requote();
        } else if (s === 422) {
            errors.value = e.response.data.errors || {};
            uuid = newUuid(); // nothing was posted: the next attempt is a new submission
        } else {
            notice.value = t('pos.error'); // unknown outcome: keep the SAME uuid so a retry can never post twice
        }
    } finally { busy.submit = false; }
}
</script>

<template>
    <Head :title="t('pos.title')" />
    <AppLayout :title="t('pos.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('pos.title') }}</h1><p>{{ t('pos.subtitle') }}</p></div>
        </div>

        <div class="zj-card zj-card-b pos-rates">
            <b>{{ t('pos.todayRates') }}:</b>
            <span v-for="r in rates" :key="r.code" class="zj-num">{{ r.code }} {{ r.per_bhori ? money(r.per_bhori) : t('pos.noRate') }}</span>
        </div>

        <div class="pos-grid">
            <section class="zj-card">
                <div class="zj-card-h">{{ t('pos.cart') }}</div>
                <div class="zj-card-b">
                    <form class="zj-field" role="search" @submit.prevent="find">
                        <label for="pos-q">{{ t('pos.search') }}</label>
                        <div class="pos-row">
                            <input id="pos-q" v-model="search" type="search" autocomplete="off" autofocus :placeholder="t('pos.search')">
                            <button class="zj-btn" type="submit">{{ t('pos.add') }}</button>
                        </div>
                        <p class="zj-hint">{{ t('pos.searchHelp') }}</p>
                    </form>
                    <ul v-if="matches.length" class="pos-list">
                        <li v-for="m in matches" :key="m.id"><button type="button" class="zj-btn zj-btn--sm" @click="add(m)"><ProductThumb :src="m.photo" :alt="m.tag_no" :size="36" /> <span class="zj-num">{{ m.tag_no }}</span> {{ m.name || '' }} · {{ m.purity }} · {{ formatGrams(m.net_weight.grams, { lang }) }}</button></li>
                    </ul>
                    <p v-else-if="searched" class="zj-muted">{{ t('pos.noMatch') }}</p>

                    <p v-if="!cart.length && !ornCart.length" class="zj-empty">{{ t('pos.cartEmpty') }}</p>
                    <div v-for="(l, i) in cart" :key="l.id" class="pos-line">
                        <div class="pos-row">
                            <div><b class="zj-num">{{ l.tag_no }}</b> {{ l.name || '' }} <span class="zj-muted">{{ l.purity }}</span></div>
                            <button type="button" class="zj-btn zj-btn--sm" @click="remove(i)">{{ t('pos.remove') }}</button>
                        </div>
                        <WeightText :weight="l.net_weight" />
                        <template v-if="lineOf(l.id)">
                            <p class="zj-muted">{{ t('pos.rate') }}: <b class="zj-num">{{ money(lineOf(l.id).rate_per_bhori) }}</b> · {{ lineOf(l.id).rate_source === 'manual' ? t('pos.rateManual') : t('pos.rateBook') }}</p>
                            <p class="zj-num">{{ t('sales.goldValue') }} {{ money(lineOf(l.id).gold_value) }} · {{ t('sales.wastage') }} {{ money(lineOf(l.id).wastage_value_amount) }} · {{ t('sales.making') }} {{ money(lineOf(l.id).making_charge) }} · {{ t('sales.stone') }} {{ money(lineOf(l.id).stone_charge) }}<template v-if="/[1-9]/.test(lineOf(l.id).tax)"> · {{ t('sales.tax') }} {{ money(lineOf(l.id).tax) }}</template> → <b>{{ money(lineOf(l.id).line_total) }}</b></p>
                        </template>
                        <div v-if="can.discount" class="pos-row">
                            <label class="zj-field">{{ t('pos.lineDiscount') }}<input :value="l.discount" inputmode="decimal" @input="numberField(l, 'discount', $event)"></label>
                            <label class="zj-field">{{ t('pos.rateOverride') }}<input :value="l.rate" inputmode="decimal" @input="numberField(l, 'rate', $event)"></label>
                        </div>
                        <p v-if="errors[`items.${i}`] || errors[`items.${i}.discount`] || errors[`items.${i}.rate`]" class="zj-err">{{ (errors[`items.${i}`] || errors[`items.${i}.discount`] || errors[`items.${i}.rate`])[0] }}</p>
                    </div>
                </div>

                <template v-if="ornaments">
                    <div class="zj-card-h">{{ t('orn.pos.section') }}</div>
                    <div class="zj-card-b">
                        <form class="zj-field" role="search" @submit.prevent="findOrnament">
                            <label for="pos-orn-q">{{ t('orn.pos.search') }}</label>
                            <div class="pos-row">
                                <input id="pos-orn-q" v-model="ornSearch" type="search" autocomplete="off" :placeholder="t('orn.pos.search')">
                                <button class="zj-btn" type="submit">{{ t('orn.pos.find') }}</button>
                            </div>
                        </form>
                        <ul v-if="ornMatches.length" class="pos-list">
                            <li v-for="m in ornMatches" :key="m.id"><button type="button" class="zj-btn zj-btn--sm" @click="addOrnament(m)"><ProductThumb :src="m.photo" :alt="m.code" :size="36" /> <span class="zj-num">{{ m.code }}</span> {{ m.name }} · {{ money(m.sale_price) }} · {{ t('orn.pos.available', { n: m.quantity }) }}</button></li>
                        </ul>
                        <p v-else-if="ornSearched" class="zj-muted">{{ t('orn.pos.noMatch') }}</p>
                        <div v-for="(l, i) in ornCart" :key="`o${l.id}`" class="pos-line">
                            <div class="pos-row">
                                <div><b class="zj-num">{{ l.code }}</b> {{ l.name }} <span class="zj-muted">{{ t('orn.pos.available', { n: l.available }) }}</span></div>
                                <button type="button" class="zj-btn zj-btn--sm" @click="removeOrnament(i)">{{ t('pos.remove') }}</button>
                            </div>
                            <div class="pos-row">
                                <label class="zj-field">{{ t('orn.qty') }}<input :value="l.quantity" inputmode="numeric" @input="wholeNumber(l, 'quantity', $event)"></label>
                                <template v-if="can.discount">
                                    <label class="zj-field">{{ t('pos.lineDiscount') }}<input :value="l.discount" inputmode="decimal" @input="numberField(l, 'discount', $event)"></label>
                                    <label class="zj-field">{{ t('orn.pos.priceOverride') }}<input :value="l.price" inputmode="decimal" @input="numberField(l, 'price', $event)"></label>
                                </template>
                            </div>
                            <p v-if="ornLineOf(l.id)" class="zj-num">{{ t('orn.pos.unitPrice') }} {{ money(ornLineOf(l.id).unit_price) }} × {{ ornLineOf(l.id).quantity }} = {{ money(ornLineOf(l.id).subtotal) }}<template v-if="/[1-9]/.test(ornLineOf(l.id).line_discount)"> − {{ money(ornLineOf(l.id).line_discount) }}</template><template v-if="/[1-9]/.test(ornLineOf(l.id).tax)"> · {{ t('sales.tax') }} {{ money(ornLineOf(l.id).tax) }}</template> → <b>{{ money(ornLineOf(l.id).line_total) }}</b></p>
                            <p v-if="ornErr(i)" class="zj-err">{{ ornErr(i) }}</p>
                        </div>
                        <p v-if="errors.ornaments" class="zj-err">{{ errors.ornaments[0] }}</p>
                    </div>
                </template>
            </section>

            <section class="zj-card">
                <div class="zj-card-h">{{ t('pos.customer') }}</div>
                <div class="zj-card-b">
                    <div v-if="party" class="pos-row"><b>{{ party.name }}</b> <span class="zj-num zj-muted">{{ party.phone }}</span><button type="button" class="zj-btn zj-btn--sm" @click="party = null">{{ t('pos.customerClear') }}</button></div>
                    <template v-else>
                        <p class="zj-muted">{{ t('pos.walkIn') }}</p>
                        <input v-model="customerQ" type="search" autocomplete="off" :placeholder="t('pos.customerSearch')" :aria-label="t('pos.customerSearch')" @input="findCustomer">
                        <ul v-if="customers.length" class="pos-list"><li v-for="c in customers" :key="c.id"><button type="button" class="zj-btn zj-btn--sm" @click="pickCustomer(c)">{{ c.name }} · <span class="zj-num">{{ c.phone }}</span></button></li></ul>
                    </template>
                    <p v-if="errors.party_id" class="zj-err">{{ errors.party_id[0] }}</p>
                </div>

                <template v-if="oldGold">
                    <div class="zj-card-h">{{ t('oldgold.posSection') }}</div>
                    <div class="zj-card-b">
                        <p class="zj-hint">{{ t('oldgold.posHint') }}</p>
                        <OldGoldLines v-model="oldLines" :purities="oldGold.purities" :deduction-percent="oldGold.deductionPercent" :quote="quote?.old_gold || null" :errors="errors" prefix="old_gold.lines" />
                        <p v-if="errors.old_gold" class="zj-err">{{ errors.old_gold[0] }}</p>
                    </div>
                </template>

                <div class="zj-card-h">{{ t('pos.payments') }}</div>
                <div class="zj-card-b">
                    <div v-for="(p, i) in payments" :key="i" class="pos-row">
                        <select v-model="p.method" :aria-label="t('pos.method')"><option v-for="m in methods" :key="m" :value="m">{{ t(`pos.method.${m}`) }}</option></select>
                        <input :value="p.amount" inputmode="decimal" :placeholder="t('pos.amount')" :aria-label="t('pos.amount')" @input="numberField(p, 'amount', $event)">
                        <button type="button" class="zj-btn zj-btn--sm" @click="payFull(p)">{{ t('pos.payFull') }}</button>
                        <input v-if="p.method !== 'cash'" v-model="p.reference" maxlength="120" :placeholder="t('pos.reference')" :aria-label="t('pos.reference')">
                    </div>
                    <button type="button" class="zj-btn zj-btn--sm" @click="payments.push({ method: 'cash', amount: '', reference: '' })">{{ t('pos.addPayment') }}</button>
                    <p v-if="errors.payments" class="zj-err">{{ errors.payments[0] }}</p>
                </div>

                <div class="zj-card-b">
                    <p v-if="busy.quote" class="zj-muted">{{ t('pos.pricing') }}</p>
                    <table v-if="totals" class="zj-table pos-totals">
                        <tbody>
                            <tr><td>{{ t('sales.subtotal') }}</td><td class="r zj-num">{{ money(totals.subtotal) }}</td></tr>
                            <tr v-if="/[1-9]/.test(totals.discount_total)"><td>{{ t('sales.discount') }}</td><td class="r zj-num">−{{ money(totals.discount_total) }}</td></tr>
                            <tr v-if="/[1-9]/.test(totals.tax_total)"><td>{{ t('sales.tax') }}</td><td class="r zj-num">{{ money(totals.tax_total) }}</td></tr>
                            <tr v-if="/[1-9]/.test(totals.round_off)"><td>{{ t('sales.roundOff') }}</td><td class="r zj-num">{{ money(totals.round_off) }}</td></tr>
                            <tr><th>{{ t('sales.grandTotal') }}</th><th class="r zj-num">{{ money(totals.grand_total) }}</th></tr>
                            <tr v-if="totals.old_gold_total"><td>{{ t('oldgold.totalValue') }}</td><td class="r zj-num">−{{ money(totals.old_gold_total) }}</td></tr>
                            <tr><td>{{ t('sales.paid') }}</td><td class="r zj-num">{{ money(totals.paid_total) }}</td></tr>
                            <tr><th>{{ t('sales.due') }}</th><th class="r zj-num">{{ money(totals.due_total) }}</th></tr>
                        </tbody>
                    </table>
                    <p v-if="firstError && !Object.keys(errors).some((k) => k.startsWith('items.') || k.startsWith('ornaments.') || k === 'payments' || k === 'party_id')" class="zj-err">{{ firstError }}</p>
                    <p v-if="blocker" class="zj-alert is-warn">{{ blocker }}</p>
                    <p v-if="notice" class="zj-alert is-warn" role="alert">{{ notice }}</p>
                    <button type="button" class="zj-btn zj-btn--primary zj-btn--block" :disabled="!totals || !!blocker || busy.submit || busy.quote" @click="submit">{{ busy.submit ? t('pos.submitting') : t('pos.submit') }}</button>
                </div>
            </section>
        </div>
    </AppLayout>
</template>

<style scoped>
.pos-grid { display: grid; gap: 16px; grid-template-columns: 1fr; margin-top: 16px; }
@media (min-width: 960px) { .pos-grid { grid-template-columns: 3fr 2fr; } }
.pos-row { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; justify-content: space-between; }
.pos-row input, .pos-row select { flex: 1 1 120px; min-width: 0; }
.pos-line { border-top: 1px solid var(--zj-line, #e5e7eb); padding: 10px 0; }
.pos-list { list-style: none; padding: 0; display: grid; gap: 6px; }
.pos-rates { display: flex; flex-wrap: wrap; gap: 12px; }
.pos-totals td, .pos-totals th { padding: 4px 6px; }
</style>
