<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightInput from '@/Components/ui/WeightInput.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';

/**
 * Open a mortgage. The interest terms are pre-filled ONLY from the shop's own settings; anything the shop has not set
 * stays empty and must be chosen. All weights and money stay strings; the server converts and computes everything.
 */
const props = defineProps({ defaults: Object, today: String, purities: Array, customers: Array, methods: Array });
const { t, lang } = useI18n();

const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`);
const blankItem = () => ({ description: '', purity_id: '', gross: { mode: 'gram', gram: '' }, stone: { mode: 'gram', gram: '' }, appraised_value: '', photo: null });

const party = ref(null);
const customerQ = ref('');
function findCustomer() {
    router.reload({ only: ['customers'], data: { customer: customerQ.value.trim() } });
}
function pickCustomer(c) { party.value = c; form.party_id = c.id; customerQ.value = ''; }

const form = useForm({
    client_uuid: newUuid(),
    party_id: '',
    start_date: props.today,
    maturity_date: '',
    principal: '',
    disbursed_via: 'cash',
    interest_method: props.defaults.interest_method || '',
    monthly_rate_percent: props.defaults.monthly_rate_percent || '',
    fixed_monthly_amount: props.defaults.fixed_monthly_amount || '',
    day_count: props.defaults.day_count || '',
    allocation: props.defaults.allocation || '',
    minimum_charge_days: props.defaults.minimum_charge_days || '0',
    grace_days: props.defaults.grace_days || '0',
    // interest rounding comes from the shop's saved default policy (Settings); the engine default is 2 places, half-up
    rounding_scale: props.defaults.rounding_scale ?? '2',
    rounding_mode: props.defaults.rounding_mode || 'half_up',
    notes: '',
    items: [blankItem()],
});
const num = (key, e) => { form[key] = cleanNumberInput(e.target.value); };
const purityLabel = (p) => (lang.value === 'en' ? p.label_en : p.label_bn) || p.code;

function submit() {
    form.transform((d) => ({
        ...d,
        monthly_rate_percent: d.interest_method === 'fixed_per_month' ? null : d.monthly_rate_percent,
        fixed_monthly_amount: d.interest_method === 'fixed_per_month' ? d.fixed_monthly_amount : null,
    })).post(route('app.mortgages.store'), { forceFormData: true, preserveScroll: true });
}
</script>

<template>
    <Head :title="t('mortgage.new')" />
    <AppLayout :title="t('mortgage.new')">
        <div class="zj-pagehead">
            <div><h1>{{ t('mortgage.new') }}</h1><p>{{ t('mortgage.subtitle') }}</p></div>
            <div class="zj-actions"><Link :href="route('app.mortgages.index')" class="zj-btn">{{ t('mortgage.back') }}</Link></div>
        </div>

        <form @submit.prevent="submit">
            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ t('mortgage.customer') }}</div>
                <div v-if="party"><b>{{ party.name }}</b> <span class="zj-num zj-muted">{{ party.phone }}</span>
                    <button type="button" class="zj-btn zj-btn--sm" @click="party = null; form.party_id = ''">{{ t('mortgage.customerClear') }}</button></div>
                <div v-else>
                    <input v-model="customerQ" type="search" autocomplete="off" :placeholder="t('mortgage.customerSearch')" :aria-label="t('mortgage.customerSearch')" @input="findCustomer">
                    <ul v-if="customers.length" class="mg-list"><li v-for="c in customers" :key="c.id"><button type="button" class="zj-btn zj-btn--sm" @click="pickCustomer(c)">{{ c.name }} · <span class="zj-num">{{ c.phone }}</span></button></li></ul>
                </div>
                <div v-if="form.errors.party_id" class="zj-err">{{ form.errors.party_id }}</div>
            </section>

            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ t('mortgage.terms') }}</div>
                <p class="zj-hint">{{ t('mortgage.termsHelp') }}</p>
                <div class="mg-grid">
                    <label class="zj-field">{{ t('mortgage.principal') }}<input :value="form.principal" inputmode="decimal" @input="num('principal', $event)"><span v-if="form.errors.principal" class="zj-err">{{ form.errors.principal }}</span></label>
                    <label class="zj-field">{{ t('mortgage.disbursedVia') }}<select v-model="form.disbursed_via"><option v-for="m in methods" :key="m" :value="m">{{ t(`mortgage.methodPay.${m}`) }}</option></select></label>
                    <label class="zj-field">{{ t('mortgage.start') }}<input v-model="form.start_date" type="date" :max="today"><span v-if="form.errors.start_date" class="zj-err">{{ form.errors.start_date }}</span></label>
                    <label class="zj-field">{{ t('mortgage.maturity') }}<input v-model="form.maturity_date" type="date"><span v-if="form.errors.maturity_date" class="zj-err">{{ form.errors.maturity_date }}</span></label>
                    <label class="zj-field">{{ t('mortgage.method') }}
                        <select v-model="form.interest_method"><option value="">{{ t('mortgage.choose') }}</option>
                            <option v-for="m in ['simple_on_outstanding', 'flat_on_original', 'fixed_per_month']" :key="m" :value="m">{{ t(`mortgage.method.${m}`) }}</option></select>
                        <span v-if="form.errors.interest_method" class="zj-err">{{ form.errors.interest_method }}</span></label>
                    <label v-if="form.interest_method === 'fixed_per_month'" class="zj-field">{{ t('mortgage.fixedAmount') }}<input :value="form.fixed_monthly_amount" inputmode="decimal" @input="num('fixed_monthly_amount', $event)"><span v-if="form.errors.fixed_monthly_amount" class="zj-err">{{ form.errors.fixed_monthly_amount }}</span></label>
                    <label v-else class="zj-field">{{ t('mortgage.rate') }}<input :value="form.monthly_rate_percent" inputmode="decimal" @input="num('monthly_rate_percent', $event)"><span v-if="form.errors.monthly_rate_percent" class="zj-err">{{ form.errors.monthly_rate_percent }}</span></label>
                    <label class="zj-field">{{ t('mortgage.dayCount') }}
                        <select v-model="form.day_count"><option value="">{{ t('mortgage.choose') }}</option>
                            <option v-for="d in ['thirty_day_month', 'actual_365']" :key="d" :value="d">{{ t(`mortgage.dayCount.${d}`) }}</option></select>
                        <span v-if="form.errors.day_count" class="zj-err">{{ form.errors.day_count }}</span></label>
                    <label class="zj-field">{{ t('mortgage.allocation') }}
                        <select v-model="form.allocation"><option value="">{{ t('mortgage.choose') }}</option>
                            <option v-for="a in ['interest_first', 'principal_first']" :key="a" :value="a">{{ t(`mortgage.allocation.${a}`) }}</option></select>
                        <span v-if="form.errors.allocation" class="zj-err">{{ form.errors.allocation }}</span></label>
                    <label class="zj-field">{{ t('mortgage.minimumChargeDays') }}<input :value="form.minimum_charge_days" inputmode="numeric" @input="num('minimum_charge_days', $event)"></label>
                    <label class="zj-field">{{ t('mortgage.graceDays') }}<input :value="form.grace_days" inputmode="numeric" @input="num('grace_days', $event)"></label>
                    <p class="zj-hint">{{ t('settings2.roundingScale') }}: <span class="zj-num">{{ form.rounding_scale }}</span> · {{ t('settings2.roundingMode') }}: {{ t(`settings2.rounding.${form.rounding_mode}`) }}</p>
                </div>
            </section>

            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ t('mortgage.items') }}</div>
                <div v-if="form.errors.items" class="zj-err">{{ form.errors.items }}</div>
                <div v-for="(it, i) in form.items" :key="i" class="mg-item">
                    <div class="mg-grid">
                        <label class="zj-field">{{ t('mortgage.description') }}<input v-model="it.description" maxlength="255"><span v-if="form.errors[`items.${i}.description`]" class="zj-err">{{ form.errors[`items.${i}.description`] }}</span></label>
                        <label class="zj-field">{{ t('mortgage.purity') }}
                            <select v-model="it.purity_id"><option value="">{{ t('mortgage.choose') }}</option><option v-for="p in purities" :key="p.id" :value="p.id">{{ purityLabel(p) }}</option></select>
                            <span v-if="form.errors[`items.${i}.purity_id`]" class="zj-err">{{ form.errors[`items.${i}.purity_id`] }}</span></label>
                        <WeightInput v-model="it.gross" :label="t('mortgage.gross')" :error="form.errors[`items.${i}.gross`] || ''" />
                        <WeightInput v-model="it.stone" :label="t('mortgage.stone')" :error="form.errors[`items.${i}.stone`] || ''" />
                        <label class="zj-field">{{ t('mortgage.appraised') }}<input :value="it.appraised_value" inputmode="decimal" @input="it.appraised_value = cleanNumberInput($event.target.value)"></label>
                        <label class="zj-field">{{ t('mortgage.photo') }}<input type="file" accept="image/*" @change="it.photo = $event.target.files[0] || null"><span v-if="form.errors[`items.${i}.photo`]" class="zj-err">{{ form.errors[`items.${i}.photo`] }}</span></label>
                    </div>
                    <button v-if="form.items.length > 1" type="button" class="zj-btn zj-btn--sm" @click="form.items.splice(i, 1)">{{ t('mortgage.removeItem') }}</button>
                </div>
                <button type="button" class="zj-btn" @click="form.items.push(blankItem())">{{ t('mortgage.addItem') }}</button>
            </section>

            <section class="zj-card zj-card-b">
                <label class="zj-field">{{ t('mortgage.notes') }}<textarea v-model="form.notes" maxlength="500" rows="2"></textarea></label>
                <div v-if="form.errors.mortgage" class="zj-err">{{ form.errors.mortgage }}</div>
                <button type="submit" class="zj-btn zj-btn--primary" :disabled="form.processing">{{ form.processing ? t('mortgage.saving') : t('mortgage.save') }}</button>
            </section>
        </form>
    </AppLayout>
</template>

<style scoped>
.mg-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; }
.mg-item { border-top: 1px solid var(--zj-line, #ddd); padding: 12px 0; }
.mg-list { list-style: none; padding: 0; margin: 8px 0 0; display: flex; flex-direction: column; gap: 6px; }
.zj-card { margin-bottom: 16px; }
</style>
