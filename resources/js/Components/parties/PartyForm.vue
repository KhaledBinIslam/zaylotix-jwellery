<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';
import { cleanPhoneInput } from '@/support/parties';

/**
 * The add / edit form for a customer or supplier. `party` is null when adding. The NID is never sent down for
 * editing: a blank NID box keeps the stored one, typing replaces it, the checkbox removes it. The credit limit is a
 * money STRING end to end. A duplicate phone comes back from the server as `duplicates`; the person confirms with
 * "Save anyway" (confirm_duplicate) — nothing is saved before that.
 */
const props = defineProps({
    role: { type: String, required: true }, // 'customer' | 'supplier'
    party: { type: Object, default: null },
    duplicates: { type: Object, default: null },
});
const emit = defineEmits(['saved', 'cancel']);
const { t, lang } = useI18n();

const base = computed(() => (props.role === 'supplier' ? 'app.suppliers' : 'app.customers'));
const p = props.party || {};
const form = useForm({
    name: p.name || '',
    name_en: p.name_en || '',
    phone: p.phone || '',
    phone2: p.phone2 || '',
    email: p.email || '',
    address: p.address || '',
    area: p.area || '',
    nid: '',
    clear_nid: false,
    birthday: p.birthday || '',
    anniversary: p.anniversary || '',
    notes: p.notes || '',
    credit_limit: p.credit_limit || '',
    is_customer: props.role === 'customer' ? true : !!p.is_customer,
    is_supplier: props.role === 'supplier' ? true : !!p.is_supplier,
    confirm_duplicate: false,
});

// duplicate warning: shown when the server answers with matches, hidden as soon as a number is edited
const showDup = ref(false);
watch(() => props.duplicates, (d) => { showDup.value = !!d; });
watch(() => [form.phone, form.phone2], () => { showDup.value = false; form.confirm_duplicate = false; });

function submit(confirm = false) {
    form.confirm_duplicate = confirm;
    const options = { preserveScroll: true, onSuccess: () => emit('saved') };
    if (props.party) form.put(route(`${base.value}.update`, props.party.id), options);
    else form.post(route(`${base.value}.store`), options);
}

const err = (k) => form.errors[k];
const other = computed(() => (props.role === 'supplier' ? 'is_customer' : 'is_supplier'));
const otherLabel = computed(() => (props.role === 'supplier' ? t('parties.alsoCustomer') : t('parties.alsoSupplier')));
const roleLabel = computed(() => t(`parties.role.${props.role}`));
const moreCount = computed(() => Math.max(0, (props.duplicates?.count || 0) - (props.duplicates?.matches?.length || 0)));
</script>

<template>
    <form @submit.prevent="submit(false)">
        <div class="zj-row">
            <div class="zj-field"><label for="pf-name">{{ t('parties.name') }} *</label><input id="pf-name" v-model="form.name" required maxlength="255" autocomplete="off"><div v-if="err('name')" class="zj-err">{{ err('name') }}</div></div>
            <div class="zj-field"><label for="pf-name-en">{{ t('parties.nameEn') }}</label><input id="pf-name-en" v-model="form.name_en" maxlength="255" autocomplete="off"><div v-if="err('name_en')" class="zj-err">{{ err('name_en') }}</div></div>
        </div>

        <div class="zj-row">
            <div class="zj-field">
                <label for="pf-phone">{{ t('parties.phone') }}</label>
                <input id="pf-phone" v-model="form.phone" inputmode="tel" maxlength="32" autocomplete="off" @input="form.phone = cleanPhoneInput($event.target.value)">
                <div class="zj-hint">{{ t('parties.phoneHint') }}</div>
                <div v-if="err('phone')" class="zj-err">{{ err('phone') }}</div>
            </div>
            <div class="zj-field">
                <label for="pf-phone2">{{ t('parties.phone2') }}</label>
                <input id="pf-phone2" v-model="form.phone2" inputmode="tel" maxlength="32" autocomplete="off" @input="form.phone2 = cleanPhoneInput($event.target.value)">
                <div v-if="err('phone2')" class="zj-err">{{ err('phone2') }}</div>
            </div>
        </div>

        <div v-if="showDup && duplicates" class="zj-alert is-warn" role="alert" style="flex-direction:column;margin-bottom:14px">
            <b>{{ t('parties.dup.title') }}</b>
            <ul style="margin:6px 0 0;padding-left:18px">
                <li v-for="m in duplicates.matches" :key="m.id" style="overflow-wrap:anywhere">
                    <b>{{ m.name }}</b> · {{ m.phone }}
                    <span v-if="m.is_customer" class="zj-badge" style="margin-left:4px">{{ t('parties.role.customer') }}</span>
                    <span v-if="m.is_supplier" class="zj-badge" style="margin-left:4px">{{ t('parties.role.supplier') }}</span>
                    <span v-if="!m.is_active" class="zj-badge" style="margin-left:4px">{{ t('parties.status.inactive') }}</span>
                </li>
            </ul>
            <div v-if="!duplicates.matches.length" style="margin-top:4px">{{ t('parties.dup.hidden', { n: duplicates.count }) }}</div>
            <div v-else-if="moreCount" style="margin-top:4px">{{ t('parties.dup.more', { n: moreCount }) }}</div>
            <div class="zj-hint" style="margin:6px 0 10px">{{ t('parties.dup.help') }}</div>
            <button type="button" class="zj-btn zj-btn--accent" :disabled="form.processing" @click="submit(true)">{{ t('parties.dup.confirm') }}</button>
        </div>

        <div class="zj-row">
            <div class="zj-field"><label for="pf-email">{{ t('parties.email') }}</label><input id="pf-email" v-model="form.email" type="email" maxlength="255" autocomplete="off"><div v-if="err('email')" class="zj-err">{{ err('email') }}</div></div>
            <div class="zj-field"><label for="pf-area">{{ t('parties.area') }}</label><input id="pf-area" v-model="form.area" maxlength="255" autocomplete="off"><div v-if="err('area')" class="zj-err">{{ err('area') }}</div></div>
        </div>
        <div class="zj-field"><label for="pf-address">{{ t('parties.address') }}</label><input id="pf-address" v-model="form.address" maxlength="500" autocomplete="off"><div v-if="err('address')" class="zj-err">{{ err('address') }}</div></div>

        <div class="zj-row">
            <div class="zj-field"><label for="pf-birthday">{{ t('parties.birthday') }}</label><input id="pf-birthday" v-model="form.birthday" type="date"><div v-if="err('birthday')" class="zj-err">{{ err('birthday') }}</div></div>
            <div class="zj-field"><label for="pf-anniv">{{ t('parties.anniversary') }}</label><input id="pf-anniv" v-model="form.anniversary" type="date"><div v-if="err('anniversary')" class="zj-err">{{ err('anniversary') }}</div></div>
        </div>

        <div class="zj-row">
            <div class="zj-field">
                <label for="pf-nid">{{ t('parties.nid') }}</label>
                <input id="pf-nid" v-model="form.nid" maxlength="30" autocomplete="off" :disabled="form.clear_nid" :placeholder="party?.has_nid ? t('parties.nidKeep') : ''" @input="form.nid = $event.target.value.replace(/[০-৯]/g, (d) => '০১২৩৪৫৬৭৮৯'.indexOf(d))">
                <div class="zj-hint">{{ t('parties.nidHint') }}</div>
                <label v-if="party?.has_nid" style="display:flex;gap:8px;align-items:center;margin-top:6px;font-weight:600"><input v-model="form.clear_nid" type="checkbox"> {{ t('parties.nidClear') }}</label>
                <div v-if="err('nid')" class="zj-err">{{ err('nid') }}</div>
            </div>
            <div class="zj-field">
                <label for="pf-credit">{{ t('parties.creditLimit') }}</label>
                <input id="pf-credit" :value="form.credit_limit" inputmode="decimal" autocomplete="off" placeholder="0.00" @input="form.credit_limit = cleanNumberInput($event.target.value)">
                <div class="zj-hint">{{ t('parties.creditLimitHint') }}</div>
                <div v-if="err('credit_limit')" class="zj-err">{{ err('credit_limit') }}</div>
            </div>
        </div>

        <div class="zj-field"><label for="pf-notes">{{ t('parties.notes') }}</label><textarea id="pf-notes" v-model="form.notes" rows="3" maxlength="2000" /><div v-if="err('notes')" class="zj-err">{{ err('notes') }}</div></div>

        <div class="zj-field">
            <label>{{ t('parties.roles') }}</label>
            <div style="display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center">
                <label style="display:flex;gap:8px;align-items:center;font-weight:600"><input type="checkbox" checked disabled> {{ roleLabel }}</label>
                <label style="display:flex;gap:8px;align-items:center;font-weight:600"><input v-model="form[other]" type="checkbox"> {{ otherLabel }}</label>
                <span v-if="party?.is_karigar" class="zj-badge is-info">{{ t('parties.role.karigar') }}</span>
            </div>
            <div v-if="err('is_customer') || err('is_supplier')" class="zj-err">{{ err('is_customer') || err('is_supplier') }}</div>
        </div>

        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button type="submit" class="zj-btn zj-btn--primary" style="flex:1 1 160px" :disabled="form.processing">{{ form.processing ? t('common.saving') : t('common.save') }}</button>
            <button type="button" class="zj-btn" style="flex:1 1 120px" :disabled="form.processing" @click="emit('cancel')">{{ t('common.cancel') }}</button>
        </div>
    </form>
</template>
