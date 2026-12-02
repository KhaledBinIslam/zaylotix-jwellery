<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';

const props = defineProps({ shop: Object, settings: Object, isBranch: Boolean });
const { t } = useI18n();
const mp = props.settings.mortgage?.default_policy ?? {};

const info = useForm({
    name: props.shop.name || '',
    name_en: props.shop.name_en || '',
    address: props.shop.address || '',
    area: props.shop.area || '',
    email: props.shop.email || '',
    website: props.shop.website || '',
    trade_license_no: props.shop.trade_license_no || '',
    tin_no: props.shop.tin_no || '',
    bin_no: props.shop.bin_no || '',
    receipt_footer: props.shop.receipt_footer || '',
});

const prefs = useForm({
    pricing: {
        vat_rate: props.settings.pricing.vat_rate ?? '',
        vat_base: props.settings.pricing.vat_base ?? '',
        rounding_mode: props.settings.pricing.rounding_mode ?? 'half_up',
        round_step: props.settings.pricing.round_step ?? '',
    },
    rates: {
        require_approval: !!props.settings.rates.require_approval,
        alert_change_percent: props.settings.rates.alert_change_percent ?? '',
    },
    invoice: {
        prefix: props.settings.invoice.prefix ?? 'INV',
        paper: props.settings.invoice.paper ?? 'a4',
    },
    inventory: {
        tag_prefix: props.settings.inventory?.tag_prefix ?? '',
        require_adjust_approval: props.settings.inventory?.require_adjust_approval !== false,
    },
    invoicing: {
        number_prefix: props.settings.invoicing?.number_prefix ?? '',
    },
    oldgold: {
        deduction_percent: props.settings.oldgold?.deduction_percent ?? '',
    },
    mortgage: {
        default_policy: {
            method: mp.method ?? '',
            monthly_rate_percent: mp.monthly_rate_percent ?? '',
            fixed_monthly_amount: mp.fixed_monthly_amount ?? '',
            day_count: mp.day_count ?? '',
            allocation: mp.allocation ?? '',
            grace_days: mp.grace_days ?? '',
            minimum_charge_days: mp.minimum_charge_days ?? '',
            rounding_scale: mp.rounding_scale ?? '',
            rounding_mode: mp.rounding_mode ?? '',
        },
        agreement_text: props.settings.mortgage?.agreement_text ?? '',
        receipt_text: props.settings.mortgage?.receipt_text ?? '',
        due_soon_days: props.settings.mortgage?.due_soon_days ?? '',
        number_prefix: props.settings.mortgage?.number_prefix ?? '',
    },
    karigar: {
        default_wastage_percent: props.settings.karigar?.default_wastage_percent ?? '',
        number_prefix: props.settings.karigar?.number_prefix ?? '',
    },
});

const METHODS = ['simple_on_outstanding', 'flat_on_original', 'fixed_per_month'];
const DAY_COUNTS = ['thirty_day_month', 'actual_365'];
const ALLOCATIONS = ['interest_first', 'principal_first'];
const MORTGAGE_ROUNDING = ['half_up', 'half_even', 'half_down', 'down', 'up', 'floor', 'ceiling'];
const textMax = props.settings.mortgage?.text_max ?? 5000;
const upper = (obj, key) => { obj[key] = String(obj[key] ?? '').toUpperCase().replace(/[^A-Z0-9]/g, ''); };

const logo = useForm({ logo: null });

const saveInfo = () => info.patch(route('app.settings.businessInfo'), { preserveScroll: true });
const savePrefs = () => prefs.patch(route('app.settings.update'), { preserveScroll: true });
const saveLogo = () => logo.post(route('app.settings.logo'), { preserveScroll: true, forceFormData: true, onSuccess: () => logo.reset() });

const err = (form, key) => form.errors[key];
</script>

<template>
    <Head :title="t('settings.title')" />
    <AppLayout :title="t('settings.title')">
        <div class="zj-pagehead">
            <div>
                <h1>{{ t('settings.title') }}</h1>
                <p>{{ t('settings.subtitle') }}</p>
            </div>
        </div>

        <div v-if="isBranch" class="zj-alert is-warn" style="margin-bottom:16px">{{ t('settings.branchNote') }}</div>

        <!-- business details -->
        <form class="zj-card" style="margin-bottom:16px" @submit.prevent="saveInfo">
            <div class="zj-card-h">{{ t('settings.business') }}</div>
            <div class="zj-card-b">
                <div class="zj-row">
                    <div class="zj-field"><label>{{ t('settings.nameBn') }}</label><input v-model="info.name" required><div v-if="err(info, 'name')" class="zj-err">{{ err(info, 'name') }}</div></div>
                    <div class="zj-field"><label>{{ t('settings.nameEn') }}</label><input v-model="info.name_en"></div>
                </div>
                <div class="zj-row">
                    <div class="zj-field"><label>{{ t('settings.address') }}</label><input v-model="info.address"></div>
                    <div class="zj-field"><label>{{ t('settings.area') }}</label><input v-model="info.area"></div>
                </div>
                <div class="zj-row">
                    <div class="zj-field"><label>{{ t('settings.email') }}</label><input v-model="info.email" type="email"><div v-if="err(info, 'email')" class="zj-err">{{ err(info, 'email') }}</div></div>
                    <div class="zj-field"><label>{{ t('settings.website') }}</label><input v-model="info.website"></div>
                </div>
                <div class="zj-row">
                    <div class="zj-field"><label>{{ t('settings.tradeLicense') }}</label><input v-model="info.trade_license_no"></div>
                    <div class="zj-field"><label>{{ t('settings.tin') }}</label><input v-model="info.tin_no"></div>
                    <div class="zj-field"><label>{{ t('settings.bin') }}</label><input v-model="info.bin_no"></div>
                </div>
                <div class="zj-field"><label>{{ t('settings.receiptFooter') }}</label><input v-model="info.receipt_footer"></div>
                <button type="submit" class="zj-btn zj-btn--primary" :disabled="info.processing">{{ info.processing ? t('common.saving') : t('common.save') }}</button>
            </div>
        </form>

        <!-- logo -->
        <form class="zj-card" style="margin-bottom:16px" @submit.prevent="saveLogo">
            <div class="zj-card-h">{{ t('settings.logo') }}</div>
            <div class="zj-card-b" style="display:flex;gap:16px;align-items:center;flex-wrap:wrap">
                <img v-if="shop.logo_url" :src="shop.logo_url" alt="" style="width:64px;height:64px;object-fit:contain;border:1px solid var(--line);border-radius:10px">
                <div class="zj-field" style="margin:0;flex:1 1 240px">
                    <input type="file" accept="image/png,image/jpeg,image/webp" @input="logo.logo = $event.target.files[0]">
                    <div class="zj-hint">{{ t('settings.logoHelp') }}</div>
                    <div v-if="err(logo, 'logo')" class="zj-err">{{ err(logo, 'logo') }}</div>
                </div>
                <button type="submit" class="zj-btn" :disabled="!logo.logo || logo.processing">{{ t('common.save') }}</button>
            </div>
        </form>

        <!-- pricing, rates, invoice (business-wide; edited on the main shop) -->
        <form @submit.prevent="savePrefs">
            <fieldset :disabled="isBranch" style="border:0;padding:0;margin:0">
                <div class="zj-card" style="margin-bottom:16px">
                    <div class="zj-card-h">{{ t('settings.pricing') }}</div>
                    <div class="zj-card-b">
                        <div class="zj-row">
                            <div class="zj-field">
                                <label>{{ t('settings.vatRate') }}</label>
                                <input v-model="prefs.pricing.vat_rate" type="number" step="0.01" min="0" max="100" inputmode="decimal">
                                <div class="zj-hint">{{ t('settings.vatRateHelp') }}</div>
                                <div v-if="err(prefs, 'pricing.vat_rate')" class="zj-err">{{ err(prefs, 'pricing.vat_rate') }}</div>
                            </div>
                            <div class="zj-field">
                                <label>{{ t('settings.vatBase') }}</label>
                                <select v-model="prefs.pricing.vat_base">
                                    <option value="">—</option>
                                    <option v-for="b in ['all', 'making_and_wastage', 'making_only']" :key="b" :value="b">{{ t('settings.vatBase.' + b) }}</option>
                                </select>
                            </div>
                        </div>
                        <div class="zj-row">
                            <div class="zj-field">
                                <label>{{ t('settings.roundingMode') }}</label>
                                <select v-model="prefs.pricing.rounding_mode">
                                    <option v-for="m in ['half_up', 'half_even', 'down', 'up']" :key="m" :value="m">{{ t('settings.rounding.' + m) }}</option>
                                </select>
                            </div>
                            <div class="zj-field">
                                <label>{{ t('settings.roundStep') }}</label>
                                <input v-model="prefs.pricing.round_step" type="number" step="1" min="0" inputmode="numeric">
                                <div class="zj-hint">{{ t('settings.roundStepHelp') }}</div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="zj-card" style="margin-bottom:16px">
                    <div class="zj-card-h">{{ t('settings.rates') }}</div>
                    <div class="zj-card-b">
                        <label style="display:flex;gap:10px;align-items:flex-start;font-size:14.5px;margin-bottom:12px">
                            <input v-model="prefs.rates.require_approval" type="checkbox" style="margin-top:3px">
                            <span><b>{{ t('settings.requireApproval') }}</b><span class="zj-hint" style="display:block">{{ t('settings.requireApprovalHelp') }}</span></span>
                        </label>
                        <div class="zj-field" style="max-width:340px">
                            <label>{{ t('settings.alertChange') }}</label>
                            <input v-model="prefs.rates.alert_change_percent" type="number" step="0.1" min="0" max="100" inputmode="decimal">
                        </div>
                    </div>
                </div>

                <div class="zj-card" style="margin-bottom:16px">
                    <div class="zj-card-h">{{ t('settings.invoice') }}</div>
                    <div class="zj-card-b zj-row">
                        <div class="zj-field"><label>{{ t('settings.invoicePrefix') }}</label><input v-model="prefs.invoice.prefix" maxlength="10"><div v-if="err(prefs, 'invoice.prefix')" class="zj-err">{{ err(prefs, 'invoice.prefix') }}</div></div>
                        <div class="zj-field">
                            <label>{{ t('settings.invoicePaper') }}</label>
                            <select v-model="prefs.invoice.paper"><option v-for="p in ['a4', 'thermal80', 'thermal58']" :key="p" :value="p">{{ t('settings.paper.' + p) }}</option></select>
                        </div>
                    </div>
                </div>

                <!-- inventory -->
                <div class="zj-card" style="margin-bottom:16px">
                    <div class="zj-card-h">{{ t('settings2.inventory') }}</div>
                    <div class="zj-card-b">
                        <div class="zj-field" style="max-width:340px">
                            <label>{{ t('settings2.tagPrefix') }}</label>
                            <input v-model="prefs.inventory.tag_prefix" maxlength="12" autocomplete="off">
                            <div class="zj-hint">{{ t('settings2.tagPrefixHelp', { max: 12 }) }}</div>
                            <div v-if="err(prefs, 'inventory.tag_prefix')" class="zj-err">{{ err(prefs, 'inventory.tag_prefix') }}</div>
                        </div>
                        <label style="display:flex;gap:10px;align-items:flex-start;font-size:14.5px">
                            <input v-model="prefs.inventory.require_adjust_approval" type="checkbox" style="margin-top:3px">
                            <span><b>{{ t('settings2.adjustApproval') }}</b><span class="zj-hint" style="display:block">{{ t('settings2.adjustApprovalHelp') }}</span></span>
                        </label>
                    </div>
                </div>

                <!-- invoicing (sales) -->
                <div class="zj-card" style="margin-bottom:16px">
                    <div class="zj-card-h">{{ t('settings2.invoicing') }}</div>
                    <div class="zj-card-b">
                        <div class="zj-field" style="max-width:340px">
                            <label>{{ t('settings2.invoiceNumberPrefix') }}</label>
                            <input v-model="prefs.invoicing.number_prefix" maxlength="12" autocomplete="off" :placeholder="settings.invoicing?.default_prefix" @input="upper(prefs.invoicing, 'number_prefix')">
                            <div class="zj-hint">{{ t('settings2.numberPrefixHelp', { def: settings.invoicing?.default_prefix ?? '' }) }}</div>
                            <div v-if="err(prefs, 'invoicing.number_prefix')" class="zj-err">{{ err(prefs, 'invoicing.number_prefix') }}</div>
                        </div>
                    </div>
                </div>

                <!-- old gold -->
                <div class="zj-card" style="margin-bottom:16px">
                    <div class="zj-card-h">{{ t('settings2.oldgold') }}</div>
                    <div class="zj-card-b">
                        <div class="zj-alert is-warn" style="margin-bottom:12px">{{ t('settings2.legalNote') }}</div>
                        <div class="zj-field" style="max-width:340px">
                            <label>{{ t('settings2.deduction') }}</label>
                            <input v-model="prefs.oldgold.deduction_percent" type="text" inputmode="decimal" autocomplete="off">
                            <div class="zj-hint">{{ t('settings2.deductionHelp') }}</div>
                            <div v-if="err(prefs, 'oldgold.deduction_percent')" class="zj-err">{{ err(prefs, 'oldgold.deduction_percent') }}</div>
                        </div>
                    </div>
                </div>

                <!-- mortgage -->
                <div class="zj-card" style="margin-bottom:16px">
                    <div class="zj-card-h">{{ t('settings2.mortgage') }}</div>
                    <div class="zj-card-b">
                        <div class="zj-alert is-warn" style="margin-bottom:12px">{{ t('settings2.legalNote') }}</div>
                        <div class="zj-hint" style="margin-bottom:12px">{{ t('settings2.policyHelp') }}</div>
                        <div class="zj-row">
                            <div class="zj-field">
                                <label>{{ t('settings2.method') }}</label>
                                <select v-model="prefs.mortgage.default_policy.method">
                                    <option value="">{{ t('settings2.noDefault') }}</option>
                                    <option v-for="m in METHODS" :key="m" :value="m">{{ t('settings2.method.' + m) }}</option>
                                </select>
                                <div v-if="err(prefs, 'mortgage.default_policy.method')" class="zj-err">{{ err(prefs, 'mortgage.default_policy.method') }}</div>
                            </div>
                            <div v-if="prefs.mortgage.default_policy.method && prefs.mortgage.default_policy.method !== 'fixed_per_month'" class="zj-field">
                                <label>{{ t('settings2.monthlyRate') }}</label>
                                <input v-model="prefs.mortgage.default_policy.monthly_rate_percent" type="text" inputmode="decimal" autocomplete="off">
                                <div v-if="err(prefs, 'mortgage.default_policy.monthly_rate_percent')" class="zj-err">{{ err(prefs, 'mortgage.default_policy.monthly_rate_percent') }}</div>
                            </div>
                            <div v-if="prefs.mortgage.default_policy.method === 'fixed_per_month'" class="zj-field">
                                <label>{{ t('settings2.fixedAmount') }}</label>
                                <input v-model="prefs.mortgage.default_policy.fixed_monthly_amount" type="text" inputmode="decimal" autocomplete="off">
                                <div v-if="err(prefs, 'mortgage.default_policy.fixed_monthly_amount')" class="zj-err">{{ err(prefs, 'mortgage.default_policy.fixed_monthly_amount') }}</div>
                            </div>
                        </div>
                        <div v-if="prefs.mortgage.default_policy.method">
                            <div class="zj-row">
                                <div class="zj-field">
                                    <label>{{ t('settings2.dayCount') }}</label>
                                    <select v-model="prefs.mortgage.default_policy.day_count">
                                        <option value="">—</option>
                                        <option v-for="d in DAY_COUNTS" :key="d" :value="d">{{ t('settings2.dayCount.' + d) }}</option>
                                    </select>
                                    <div v-if="err(prefs, 'mortgage.default_policy.day_count')" class="zj-err">{{ err(prefs, 'mortgage.default_policy.day_count') }}</div>
                                </div>
                                <div class="zj-field">
                                    <label>{{ t('settings2.allocation') }}</label>
                                    <select v-model="prefs.mortgage.default_policy.allocation">
                                        <option value="">—</option>
                                        <option v-for="a in ALLOCATIONS" :key="a" :value="a">{{ t('settings2.allocation.' + a) }}</option>
                                    </select>
                                    <div v-if="err(prefs, 'mortgage.default_policy.allocation')" class="zj-err">{{ err(prefs, 'mortgage.default_policy.allocation') }}</div>
                                </div>
                            </div>
                            <div class="zj-row">
                                <div class="zj-field">
                                    <label>{{ t('settings2.graceDays') }}</label>
                                    <input v-model="prefs.mortgage.default_policy.grace_days" type="text" inputmode="numeric" autocomplete="off">
                                    <div v-if="err(prefs, 'mortgage.default_policy.grace_days')" class="zj-err">{{ err(prefs, 'mortgage.default_policy.grace_days') }}</div>
                                </div>
                                <div class="zj-field">
                                    <label>{{ t('settings2.minChargeDays') }}</label>
                                    <input v-model="prefs.mortgage.default_policy.minimum_charge_days" type="text" inputmode="numeric" autocomplete="off">
                                    <div v-if="err(prefs, 'mortgage.default_policy.minimum_charge_days')" class="zj-err">{{ err(prefs, 'mortgage.default_policy.minimum_charge_days') }}</div>
                                </div>
                            </div>
                            <div class="zj-row">
                                <div class="zj-field">
                                    <label>{{ t('settings2.roundingScale') }}</label>
                                    <input v-model="prefs.mortgage.default_policy.rounding_scale" type="text" inputmode="numeric" autocomplete="off" placeholder="2">
                                    <div v-if="err(prefs, 'mortgage.default_policy.rounding_scale')" class="zj-err">{{ err(prefs, 'mortgage.default_policy.rounding_scale') }}</div>
                                </div>
                                <div class="zj-field">
                                    <label>{{ t('settings2.roundingMode') }}</label>
                                    <select v-model="prefs.mortgage.default_policy.rounding_mode">
                                        <option value="">—</option>
                                        <option v-for="r in MORTGAGE_ROUNDING" :key="r" :value="r">{{ t('settings2.rounding.' + r) }}</option>
                                    </select>
                                </div>
                            </div>
                            <div class="zj-hint" style="margin-bottom:12px">{{ t('settings2.capitalisationNone') }}</div>
                        </div>
                        <div class="zj-row">
                            <div class="zj-field">
                                <label>{{ t('settings2.dueSoonDays') }}</label>
                                <input v-model="prefs.mortgage.due_soon_days" type="text" inputmode="numeric" autocomplete="off" :placeholder="String(settings.mortgage?.effective_due_soon_days ?? '')">
                                <div class="zj-hint">{{ t('settings2.dueSoonHelp', { min: 1, max: 60 }) }}</div>
                                <div v-if="err(prefs, 'mortgage.due_soon_days')" class="zj-err">{{ err(prefs, 'mortgage.due_soon_days') }}</div>
                            </div>
                            <div class="zj-field">
                                <label>{{ t('settings2.mortgagePrefix') }}</label>
                                <input v-model="prefs.mortgage.number_prefix" maxlength="12" autocomplete="off" :placeholder="settings.mortgage?.default_prefix" @input="upper(prefs.mortgage, 'number_prefix')">
                                <div class="zj-hint">{{ t('settings2.numberPrefixHelp', { def: settings.mortgage?.default_prefix ?? '' }) }}</div>
                                <div v-if="err(prefs, 'mortgage.number_prefix')" class="zj-err">{{ err(prefs, 'mortgage.number_prefix') }}</div>
                            </div>
                        </div>
                        <div class="zj-field">
                            <label>{{ t('settings2.agreementText') }}</label>
                            <textarea v-model="prefs.mortgage.agreement_text" rows="5" :maxlength="textMax"></textarea>
                            <div class="zj-hint">{{ t('settings2.plainTextHelp', { max: textMax }) }}</div>
                            <div v-if="err(prefs, 'mortgage.agreement_text')" class="zj-err">{{ err(prefs, 'mortgage.agreement_text') }}</div>
                        </div>
                        <div class="zj-field">
                            <label>{{ t('settings2.receiptText') }}</label>
                            <textarea v-model="prefs.mortgage.receipt_text" rows="3" :maxlength="textMax"></textarea>
                            <div class="zj-hint">{{ t('settings2.plainTextHelp', { max: textMax }) }}</div>
                            <div v-if="err(prefs, 'mortgage.receipt_text')" class="zj-err">{{ err(prefs, 'mortgage.receipt_text') }}</div>
                        </div>
                    </div>
                </div>

                <!-- karigar -->
                <div class="zj-card" style="margin-bottom:16px">
                    <div class="zj-card-h">{{ t('settings2.karigar') }}</div>
                    <div class="zj-card-b">
                        <div class="zj-field" style="max-width:340px">
                            <label>{{ t('settings2.karigarWastage') }}</label>
                            <input v-model="prefs.karigar.default_wastage_percent" type="text" inputmode="decimal" autocomplete="off">
                            <div class="zj-hint">{{ t('settings2.karigarWastageHelp') }}</div>
                            <div v-if="err(prefs, 'karigar.default_wastage_percent')" class="zj-err">{{ err(prefs, 'karigar.default_wastage_percent') }}</div>
                        </div>
                        <div class="zj-field" style="max-width:340px">
                            <label>{{ t('settings2.karigarPrefix') }}</label>
                            <input v-model="prefs.karigar.number_prefix" maxlength="12" autocomplete="off" :placeholder="settings.karigar?.default_prefix" @input="upper(prefs.karigar, 'number_prefix')">
                            <div class="zj-hint">{{ t('settings2.numberPrefixHelp', { def: settings.karigar?.default_prefix ?? '' }) }}</div>
                            <div v-if="err(prefs, 'karigar.number_prefix')" class="zj-err">{{ err(prefs, 'karigar.number_prefix') }}</div>
                        </div>
                    </div>
                </div>

                <button type="submit" class="zj-btn zj-btn--primary" :disabled="prefs.processing">{{ prefs.processing ? t('common.saving') : t('common.save') }}</button>
            </fieldset>
        </form>
    </AppLayout>
</template>
