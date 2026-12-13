<script setup>
import { useForm } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';

/** Add or edit one ornament product. Prices are typed as exact strings and checked by the server. */
const props = defineProps({ product: { type: Object, default: null }, categories: { type: Array, default: () => [] }, canSeeCost: { type: Boolean, default: false } });
const emit = defineEmits(['done']);
const { t } = useI18n();
const p = props.product;
const form = useForm({
    code: '', barcode: p?.barcode ?? '', name_bn: p?.name_bn ?? '', name_en: p?.name_en ?? '', category: p?.category ?? '',
    sale_price: p?.sale_price ?? '', cost_price: p?.cost_price ?? '', low_stock_level: p ? String(p.low_stock_level) : '', is_active: p ? p.is_active : true,
});
const digits = (v) => cleanNumberInput(v).replace(/[^0-9]/g, '');
function submit() {
    const opts = { preserveScroll: true, onSuccess: () => emit('done') };
    if (p) form.patch(route('app.ornaments.update', p.id), opts);
    else form.post(route('app.ornaments.store'), opts);
}
</script>

<template>
    <form @submit.prevent="submit">
        <div v-if="!product" class="zj-field">
            <label for="orn-code">{{ t('orn.codeAuto') }}</label><input id="orn-code" v-model="form.code" maxlength="40" autocomplete="off">
            <div v-if="form.errors.code" class="zj-err">{{ form.errors.code }}</div>
        </div>
        <div class="zj-field">
            <label for="orn-barcode">{{ t('orn.barcodeAuto') }}</label><input id="orn-barcode" v-model="form.barcode" maxlength="64" autocomplete="off">
            <div v-if="form.errors.barcode" class="zj-err">{{ form.errors.barcode }}</div>
        </div>
        <div class="zj-field">
            <label for="orn-name">{{ t('orn.nameBn') }}</label><input id="orn-name" v-model="form.name_bn" maxlength="255" required>
            <div v-if="form.errors.name_bn" class="zj-err">{{ form.errors.name_bn }}</div>
        </div>
        <div class="zj-field"><label for="orn-name-en">{{ t('orn.nameEn') }}</label><input id="orn-name-en" v-model="form.name_en" maxlength="255"></div>
        <div class="zj-field">
            <label for="orn-cat">{{ t('orn.category') }}</label>
            <input id="orn-cat" v-model="form.category" maxlength="60" list="orn-cats" :placeholder="t('orn.categoryHint')">
            <datalist id="orn-cats"><option v-for="c in categories" :key="c" :value="c" /></datalist>
        </div>
        <div class="zj-field">
            <label for="orn-sale">{{ t('orn.salePrice') }}</label>
            <input id="orn-sale" :value="form.sale_price" inputmode="decimal" required @input="form.sale_price = cleanNumberInput($event.target.value)">
            <div v-if="form.errors.sale_price" class="zj-err">{{ form.errors.sale_price }}</div>
        </div>
        <div v-if="canSeeCost" class="zj-field">
            <label for="orn-cost">{{ t('orn.costPrice') }}</label>
            <input id="orn-cost" :value="form.cost_price" inputmode="decimal" @input="form.cost_price = cleanNumberInput($event.target.value)">
            <div v-if="form.errors.cost_price" class="zj-err">{{ form.errors.cost_price }}</div>
        </div>
        <div class="zj-field">
            <label for="orn-low">{{ t('orn.lowLevel') }}</label>
            <input id="orn-low" :value="form.low_stock_level" inputmode="numeric" @input="form.low_stock_level = digits($event.target.value)">
            <div v-if="form.errors.low_stock_level" class="zj-err">{{ form.errors.low_stock_level }}</div>
        </div>
        <label v-if="product" class="zj-field" style="display:flex;gap:6px;align-items:center"><input v-model="form.is_active" type="checkbox"> {{ t('orn.active') }}</label>
        <div v-if="form.errors.product" class="zj-alert is-bad" role="alert">{{ form.errors.product }}</div>
        <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" :disabled="form.processing">{{ form.processing ? t('orn.saving') : t('orn.save') }}</button>
    </form>
</template>
