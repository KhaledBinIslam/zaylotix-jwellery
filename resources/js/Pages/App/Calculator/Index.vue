<script setup>
import { Head } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightInput from '@/Components/ui/WeightInput.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput, formatGrams, formatMoney, formatPlain } from '@/support/format';

/**
 * Gold calculator. The browser only collects what was typed and shows what the server returns: every weight
 * conversion, rate, making charge, wastage, discount, VAT and rounding is computed server-side with exact decimals
 * (App\Support\Gold\Pricing), using THIS shop's own tax and rounding settings.
 */
const props = defineProps({ purities: Array, tax: Object, rounding: Object });
const { t, lang } = useI18n();

const emptyWeight = () => ({ mode: 'gram', gram: '', bhori: '', ana: '', ratti: '', point: '' });
const first = props.purities.find((p) => p.rate) || props.purities[0];

const form = reactive({
    purity_id: first?.id ?? null,
    manual: false,
    rate_per_bhori: '',
    gross: emptyWeight(),
    stone: emptyWeight(),
    wastage: { type: 'none', value: '' },
    making: { type: 'none', value: '' },
    stone_charge: '',
    discount: { type: 'none', value: '' },
});

const purity = computed(() => props.purities.find((p) => p.id === form.purity_id));
const result = ref(null);
const error = ref('');
const busy = ref(false);

const hasWeight = computed(() => {
    const g = form.gross;
    return g.mode === 'gram' ? g.gram !== '' : ['bhori', 'ana', 'ratti', 'point'].some((k) => g[k] !== '');
});

function payload() {
    return {
        purity_id: form.purity_id,
        rate_per_bhori: form.manual ? form.rate_per_bhori : '',
        gross: form.gross,
        stone: form.stone,
        wastage: form.wastage,
        making: form.making,
        stone_charge: form.stone_charge,
        discount: form.discount,
    };
}

// debounced, and stale answers are dropped — a slow earlier request must never overwrite a newer result
let timer = null;
let seq = 0;
async function calculate() {
    if (!hasWeight.value || !form.purity_id) { result.value = null; error.value = ''; busy.value = false; return; }
    const mine = ++seq;
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('app.calculator.quote'), payload());
        if (mine !== seq) return;
        result.value = data;
        error.value = '';
    } catch (e) {
        if (mine !== seq) return;
        result.value = null;
        error.value = e.response?.data?.message || t('netErr.unavailable');
    } finally {
        if (mine === seq) busy.value = false;
    }
}
watch(form, () => { clearTimeout(timer); timer = setTimeout(calculate, 350); }, { deep: true });
onBeforeUnmount(() => clearTimeout(timer));

const num = (key, event) => { const v = cleanNumberInput(event.target.value); event.target.value = v; return v; };
const money = (v, scale = 2) => formatMoney(v, { scale, lang: lang.value });
const printResult = () => window.print();
const visibleLines = computed(() => {
    if (!result.value) return [];
    const b = result.value.breakdown;
    const shown = [];
    for (const l of b.lines) {
        const zero = /^-?0(\.0+)?$/.test(l.amount);
        // always show the structural lines; hide optional ones that are zero
        const optional = ['wastage_value', 'making_charge', 'stone_charge', 'discount', 'tax', 'round_off'].includes(l.key);
        if (optional && zero) continue;
        shown.push(l);
    }
    return shown;
});
const wtext = (w) => (lang.value === 'bn' ? w.text_bn : w.text_en);
const baseLabel = computed(() => props.tax?.base ? t('settings.vatBase.' + props.tax.base) : '—');
</script>

<template>
    <Head :title="t('calc.title')" />
    <AppLayout :title="t('calc.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('calc.title') }}</h1><p>{{ t('calc.subtitle') }}</p></div>
        </div>

        <div v-if="!purities.length" class="zj-alert is-warn">{{ t('calc.noRate') }}</div>

        <div v-else class="zj-grid" style="grid-template-columns:minmax(0,1.1fr) minmax(0,1fr);align-items:start">
            <!-- ================= inputs ================= -->
            <div class="zj-card no-print">
                <div class="zj-card-b">
                    <div class="zj-row">
                        <div class="zj-field">
                            <label>{{ t('calc.purity') }}</label>
                            <select v-model="form.purity_id">
                                <option v-for="p in purities" :key="p.id" :value="p.id">{{ lang === 'en' ? p.label_en : p.label_bn }} ({{ p.code }})</option>
                            </select>
                        </div>
                        <div class="zj-field">
                            <label>{{ t('calc.rate') }}</label>
                            <template v-if="!form.manual">
                                <div v-if="purity?.rate" style="font-weight:800;font-size:17px" class="zj-num">{{ money(purity.rate.per_bhori) }}</div>
                                <div v-if="purity?.rate" class="zj-hint">{{ t('calc.rateCurrent') }} · {{ t('calc.rateUpdated', { when: purity.rate.effective_at }) }}</div>
                                <div v-else class="zj-alert is-warn" style="padding:8px 10px">{{ t('calc.noRate') }}</div>
                                <button type="button" class="zj-btn zj-btn--sm" style="margin-top:6px" @click="form.manual = true">{{ t('calc.useManual') }}</button>
                            </template>
                            <template v-else>
                                <input :value="form.rate_per_bhori" inputmode="decimal" placeholder="0.00" @input="form.rate_per_bhori = num('rate', $event)">
                                <div class="zj-hint"><span class="zj-badge is-warn">{{ t('calc.manualBadge') }}</span></div>
                                <button type="button" class="zj-btn zj-btn--sm" style="margin-top:6px" @click="form.manual = false; form.rate_per_bhori = ''">{{ t('calc.useCurrent') }}</button>
                            </template>
                        </div>
                    </div>

                    <WeightInput v-model="form.gross" :label="t('calc.grossWeight')" />
                    <div class="zj-hint" style="margin:-6px 0 12px">{{ t('calc.unitsHelp') }}</div>
                    <WeightInput v-model="form.stone" :label="t('calc.stoneWeight')" />

                    <div class="zj-row">
                        <div class="zj-field">
                            <label>{{ t('calc.wastage') }}</label>
                            <select v-model="form.wastage.type"><option v-for="k in ['none', 'percent', 'grams']" :key="k" :value="k">{{ t('calc.wastage.' + k) }}</option></select>
                            <input v-if="form.wastage.type !== 'none'" :value="form.wastage.value" inputmode="decimal" placeholder="0" style="margin-top:6px" @input="form.wastage.value = num('w', $event)">
                        </div>
                        <div class="zj-field">
                            <label>{{ t('calc.making') }}</label>
                            <select v-model="form.making.type"><option v-for="k in ['none', 'per_gram', 'per_bhori', 'fixed', 'percent_of_gold']" :key="k" :value="k">{{ t('calc.making.' + k) }}</option></select>
                            <input v-if="form.making.type !== 'none'" :value="form.making.value" inputmode="decimal" placeholder="0" style="margin-top:6px" @input="form.making.value = num('m', $event)">
                        </div>
                    </div>
                    <div class="zj-row">
                        <div class="zj-field"><label>{{ t('calc.stoneCharge') }}</label><input :value="form.stone_charge" inputmode="decimal" placeholder="0" @input="form.stone_charge = num('s', $event)"></div>
                        <div class="zj-field">
                            <label>{{ t('calc.discount') }}</label>
                            <select v-model="form.discount.type"><option v-for="k in ['none', 'fixed', 'percent']" :key="k" :value="k">{{ t('calc.discount.' + k) }}</option></select>
                            <input v-if="form.discount.type !== 'none'" :value="form.discount.value" inputmode="decimal" placeholder="0" style="margin-top:6px" @input="form.discount.value = num('d', $event)">
                        </div>
                    </div>

                    <div class="zj-hint">{{ tax.configured ? t('calc.vatOn', { rate: formatPlain(tax.rate, { lang }), base: baseLabel }) : t('calc.vatOff') }}</div>
                </div>
            </div>

            <!-- ================= result ================= -->
            <div class="zj-card" style="position:sticky;top:76px">
                <div class="zj-card-h">
                    {{ t('calc.result') }}
                    <span v-if="busy" class="zj-muted" style="font-weight:600;font-size:12.5px">{{ t('calc.calculating') }}</span>
                    <button v-if="result" type="button" class="zj-btn zj-btn--sm no-print" style="margin-left:auto" @click="printResult">{{ t('common.print') }}</button>
                </div>
                <div class="zj-card-b">
                    <div v-if="error" class="zj-alert is-bad" role="alert">{{ error }}</div>
                    <div v-else-if="!result" class="zj-empty" style="padding:24px 10px">{{ t('calc.empty') }}</div>

                    <template v-else>
                        <div v-if="result.rate.manual" class="zj-alert is-warn" style="margin-bottom:12px">{{ t('calc.manualBadge') }}</div>

                        <table class="zj-table" style="margin-bottom:12px">
                            <tbody>
                                <tr v-for="l in visibleLines" :key="l.key" :style="l.key === 'grand_total' ? 'font-weight:800;font-size:17px' : (l.key === 'subtotal' ? 'font-weight:700' : '')">
                                    <td>{{ t('calc.line.' + l.key) }}</td>
                                    <td class="r">{{ money(l.amount) }}</td>
                                </tr>
                            </tbody>
                        </table>

                        <div class="zj-card" style="box-shadow:none">
                            <div class="zj-card-b" style="padding:12px 14px;font-size:13.5px">
                                <div style="display:flex;justify-content:space-between"><span class="zj-muted">{{ t('calc.rateUsed') }}</span><b class="zj-num">{{ money(result.rate.per_bhori) }} / {{ t('rates.perBhori') }}</b></div>
                                <div style="display:flex;justify-content:space-between"><span class="zj-muted">{{ t('calc.grossWeight') }}</span><b>{{ wtext(result.weights.gross) }} · {{ formatGrams(result.weights.gross.grams, { lang }) }}</b></div>
                                <div v-if="result.weights.stone.grams !== '0'" style="display:flex;justify-content:space-between"><span class="zj-muted">{{ t('calc.stoneWeight') }}</span><b>{{ formatGrams(result.weights.stone.grams, { lang }) }}</b></div>
                                <div style="display:flex;justify-content:space-between"><span class="zj-muted">{{ t('calc.net') }}</span><b>{{ wtext(result.weights.net) }} · {{ formatGrams(result.weights.net.grams, { lang }) }}</b></div>
                                <div v-if="result.weights.billable.grams !== result.weights.net.grams" style="display:flex;justify-content:space-between"><span class="zj-muted">{{ t('calc.billable') }}</span><b>{{ formatGrams(result.weights.billable.grams, { lang }) }}</b></div>
                                <div style="display:flex;justify-content:space-between"><span class="zj-muted">{{ t('calc.fine') }}</span><b>{{ formatGrams(result.weights.fine.grams, { lang }) }}</b></div>
                                <div v-if="result.breakdown.effective_price_per_gram" style="display:flex;justify-content:space-between"><span class="zj-muted">{{ t('calc.perGramEffective') }}</span><b class="zj-num">{{ money(result.breakdown.effective_price_per_gram, 2) }}</b></div>
                            </div>
                        </div>
                        <p class="zj-hint" style="margin-top:10px">{{ t('calc.estimateNote') }}</p>
                    </template>
                </div>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
@media (max-width: 1023px) {
    .zj-grid { grid-template-columns: minmax(0, 1fr) !important; }
    .zj-card[style*='sticky'] { position: static !important; }
}
</style>
