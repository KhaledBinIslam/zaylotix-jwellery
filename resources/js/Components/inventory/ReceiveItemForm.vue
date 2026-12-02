<script setup>
import { useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import WeightInput from '@/Components/ui/WeightInput.vue';
import EstimatePanel from '@/Components/inventory/EstimatePanel.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';

/**
 * "Receive item": the form that creates a tagged piece. Weights are typed in grams or bhori/ana/ratti/point (WeightInput) and
 * converted — like every other figure — by the server; the estimate panel shows what the server makes of them before saving.
 */
const props = defineProps({
    categories: { type: Array, required: true },
    purities: { type: Array, required: true },
    canSeeCost: { type: Boolean, default: false },
    nextTag: { type: String, default: '' },
    suppliers: { type: Array, default: () => [] },
});
const emit = defineEmits(['done']);
const { t, lang } = useI18n();

const emptyWeight = () => ({ mode: 'gram', gram: '', bhori: '', ana: '', ratti: '', point: '' });
const usablePurities = computed(() => props.purities.filter((p) => p.is_active && p.configured));
const activeCategories = computed(() => props.categories.filter((c) => c.is_active));
const catName = (c) => (lang.value === 'en' ? c.name_en : c.name_bn);
const purityName = (p) => (lang.value === 'en' ? p.label_en : p.label_bn);

const form = useForm({
    category_id: activeCategories.value[0]?.id ?? '',
    purity_id: usablePurities.value.find((p) => p.code === '22K')?.id ?? usablePurities.value[0]?.id ?? '',
    gross: emptyWeight(), stone: emptyWeight(),
    name_bn: '', name_en: '', design_no: '', barcode: '', notes: '',
    making: { type: 'none', value: '' }, wastage: { type: 'none', value: '' },
    stone_charge: '', cost_price: '',
    source: 'opening', paid_with: 'cash', supplier_party_id: '',
});
const sources = ['opening', 'purchase'];
const paidWiths = ['cash', 'bank', 'bkash', 'nagad', 'credit'];

const makingTypes = ['none', 'per_gram', 'per_bhori', 'fixed', 'percent_of_gold'];
const wastageTypes = ['none', 'percent', 'grams'];
const num = (event) => { const v = cleanNumberInput(event.target.value); event.target.value = v; return v; };

// ---- live estimate (debounced; a slow earlier answer never overwrites a newer one)
const estimate = ref(null);
const busy = ref(false);
let timer = null;
let seq = 0;
const hasWeight = computed(() => (form.gross.mode === 'gram' ? form.gross.gram !== '' : ['bhori', 'ana', 'ratti', 'point'].some((k) => form.gross[k] !== '')));
async function refresh() {
    if (!hasWeight.value || !form.purity_id) { estimate.value = null; busy.value = false; return; }
    const mine = ++seq;
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('app.items.estimate'), {
            purity_id: form.purity_id, gross: form.gross, stone: form.stone, making: form.making, wastage: form.wastage, stone_charge: form.stone_charge,
        });
        if (mine === seq) estimate.value = data.estimate;
    } catch {
        if (mine === seq) estimate.value = null;
    } finally {
        if (mine === seq) busy.value = false;
    }
}
watch(() => [form.purity_id, form.gross, form.stone, form.making, form.wastage, form.stone_charge], () => { clearTimeout(timer); timer = setTimeout(refresh, 350); }, { deep: true });
onBeforeUnmount(() => clearTimeout(timer));

function submit() {
    // how it was paid only matters for a purchase that has a cost
    form.transform((d) => ({ ...d, paid_with: d.source === 'purchase' && d.cost_price !== '' ? d.paid_with : '' }))
        .post(route('app.items.store'), { preserveScroll: true, onSuccess: () => emit('done') });
}
</script>

<template>
    <form @submit.prevent="submit">
        <p class="zj-hint" style="margin:0 0 10px">{{ t('items.tagAuto', { tag: nextTag }) }}</p>

        <div class="zj-row">
            <div class="zj-field">
                <label>{{ t('items.category') }}</label>
                <select v-model="form.category_id" required><option v-for="c in activeCategories" :key="c.id" :value="c.id">{{ catName(c) }}</option></select>
                <div v-if="form.errors.category_id" class="zj-err">{{ form.errors.category_id }}</div>
            </div>
            <div class="zj-field">
                <label>{{ t('calc.purity') }}</label>
                <select v-model="form.purity_id" required><option v-for="p in usablePurities" :key="p.id" :value="p.id">{{ purityName(p) }} ({{ p.code }})</option></select>
                <div v-if="!usablePurities.length" class="zj-err">{{ t('items.noPurity') }}</div>
                <div v-if="form.errors.purity_id" class="zj-err">{{ form.errors.purity_id }}</div>
            </div>
        </div>

        <WeightInput v-model="form.gross" :label="t('calc.grossWeight')" :error="form.errors.gross_weight || form.errors.gross" />
        <div class="zj-hint" style="margin:-6px 0 12px">{{ t('calc.unitsHelp') }}</div>
        <WeightInput v-model="form.stone" :label="t('calc.stoneWeight')" :error="form.errors.stone_weight" />

        <div class="zj-row">
            <div class="zj-field"><label>{{ t('items.nameBn') }}</label><input v-model="form.name_bn" maxlength="255"></div>
            <div class="zj-field"><label>{{ t('items.nameEn') }}</label><input v-model="form.name_en" maxlength="255"></div>
        </div>
        <div class="zj-row">
            <div class="zj-field"><label>{{ t('items.designNo') }}</label><input v-model="form.design_no" maxlength="60"></div>
            <div class="zj-field">
                <label>{{ t('items.barcode') }}</label><input v-model="form.barcode" maxlength="64" autocomplete="off" :placeholder="nextTag">
                <div class="zj-hint">{{ t('items.barcodeHelp') }}</div>
                <div v-if="form.errors.barcode" class="zj-err">{{ form.errors.barcode }}</div>
            </div>
        </div>

        <div class="zj-row">
            <div class="zj-field">
                <label>{{ t('calc.making') }}</label>
                <select v-model="form.making.type"><option v-for="k in makingTypes" :key="k" :value="k">{{ t('calc.making.' + k) }}</option></select>
                <input v-if="form.making.type !== 'none'" :value="form.making.value" inputmode="decimal" placeholder="0" style="margin-top:6px" @input="form.making.value = num($event)">
                <div v-if="form.errors.making_value || form.errors.making_type" class="zj-err">{{ form.errors.making_value || form.errors.making_type }}</div>
            </div>
            <div class="zj-field">
                <label>{{ t('calc.wastage') }}</label>
                <select v-model="form.wastage.type"><option v-for="k in wastageTypes" :key="k" :value="k">{{ t('calc.wastage.' + k) }}</option></select>
                <input v-if="form.wastage.type !== 'none'" :value="form.wastage.value" inputmode="decimal" placeholder="0" style="margin-top:6px" @input="form.wastage.value = num($event)">
                <div v-if="form.errors.wastage_value || form.errors.wastage_type" class="zj-err">{{ form.errors.wastage_value || form.errors.wastage_type }}</div>
            </div>
        </div>
        <div class="zj-row">
            <div class="zj-field">
                <label>{{ t('calc.stoneCharge') }}</label><input :value="form.stone_charge" inputmode="decimal" placeholder="0" @input="form.stone_charge = num($event)">
                <div v-if="form.errors.stone_charge" class="zj-err">{{ form.errors.stone_charge }}</div>
            </div>
            <div v-if="canSeeCost" class="zj-field">
                <label>{{ t('items.cost') }}</label><input :value="form.cost_price" inputmode="decimal" placeholder="0" @input="form.cost_price = num($event)">
                <div class="zj-hint">{{ t('items.costHelp') }}</div>
                <div v-if="form.errors.cost_price" class="zj-err">{{ form.errors.cost_price }}</div>
            </div>
        </div>
        <div class="zj-row">
            <div class="zj-field">
                <label>{{ t('items.source') }}</label>
                <select v-model="form.source" required><option v-for="s in sources" :key="s" :value="s">{{ t('items.source.' + s) }}</option></select>
                <div class="zj-hint">{{ t('items.sourceHelp') }}</div>
                <div v-if="form.errors.source" class="zj-err">{{ form.errors.source }}</div>
            </div>
            <div v-if="form.source === 'purchase'" class="zj-field">
                <label>{{ t('items.supplier') }}</label>
                <select v-model="form.supplier_party_id"><option value="">—</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select>
                <div v-if="form.errors.supplier_party_id" class="zj-err">{{ form.errors.supplier_party_id }}</div>
            </div>
        </div>
        <div v-if="form.source === 'purchase' && canSeeCost" class="zj-field">
            <label>{{ t('items.paidWith') }}</label>
            <select v-model="form.paid_with"><option v-for="p in paidWiths" :key="p" :value="p">{{ t('items.paidWith.' + p) }}</option></select>
            <div v-if="form.errors.paid_with" class="zj-err">{{ form.errors.paid_with }}</div>
        </div>
        <div class="zj-field"><label>{{ t('common.note') }}</label><textarea v-model="form.notes" rows="2" maxlength="2000" /></div>

        <EstimatePanel :estimate="estimate" :loading="busy" />

        <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" style="margin-top:14px" :disabled="form.processing || !usablePurities.length">{{ form.processing ? t('common.saving') : t('items.receiveSave') }}</button>
    </form>
</template>
