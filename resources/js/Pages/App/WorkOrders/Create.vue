<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput } from '@/support/format';

/**
 * New work order for a karigar. The allowed wastage % is pre-filled ONLY from the shop's own setting; when the shop has
 * none it stays empty and must be typed. Wage terms and the limit are snapshotted on the order by the server.
 */
const props = defineProps({ karigars: Array, preset: { type: Number, default: null }, defaultWastagePercent: { type: String, default: null }, today: String, wageTypes: Array });
const { t } = useI18n();
const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`);

const form = useForm({
    client_uuid: newUuid(),
    party_id: props.preset && props.karigars.some((k) => k.id === props.preset) ? props.preset : '',
    description: '',
    design: '',
    order_date: props.today,
    expected_return_date: '',
    wage_type: '',
    wage_value: '',
    allowed_wastage_percent: props.defaultWastagePercent || '',
    notes: '',
});
const num = (key, e) => { form[key] = cleanNumberInput(e.target.value); };
const submit = () => form.post(route('app.workOrders.store'), { preserveScroll: true });
</script>

<template>
    <Head :title="t('wo.new')" />
    <AppLayout :title="t('wo.new')">
        <div class="zj-pagehead">
            <div><h1>{{ t('wo.new') }}</h1><p>{{ t('wo.subtitle') }}</p></div>
            <div class="zj-actions"><Link :href="route('app.workOrders.index')" class="zj-btn">{{ t('wo.back') }}</Link></div>
        </div>

        <form class="zj-card zj-card-b" @submit.prevent="submit">
            <p v-if="!karigars.length" class="zj-alert is-warn">{{ t('wo.noKarigar') }} <Link :href="route('app.karigars.index')">{{ t('karigar.add') }}</Link></p>
            <div class="wo-grid">
                <label class="zj-field">{{ t('wo.karigar') }}
                    <select v-model="form.party_id"><option value="">{{ t('wo.chooseKarigar') }}</option><option v-for="k in karigars" :key="k.id" :value="k.id">{{ k.name }}{{ k.phone ? ` · ${k.phone}` : '' }}</option></select>
                    <span v-if="form.errors.party_id" class="zj-err">{{ form.errors.party_id }}</span></label>
                <label class="zj-field wo-wide">{{ t('wo.description') }}<input v-model="form.description" maxlength="500"><span v-if="form.errors.description" class="zj-err">{{ form.errors.description }}</span></label>
                <label class="zj-field">{{ t('wo.design') }}<input v-model="form.design" maxlength="255"></label>
                <label class="zj-field">{{ t('wo.orderDate') }}<input v-model="form.order_date" type="date" :max="today"><span v-if="form.errors.order_date" class="zj-err">{{ form.errors.order_date }}</span></label>
                <label class="zj-field">{{ t('wo.expected') }}<input v-model="form.expected_return_date" type="date"><span v-if="form.errors.expected_return_date" class="zj-err">{{ form.errors.expected_return_date }}</span></label>
                <label class="zj-field">{{ t('wo.wageType') }}
                    <select v-model="form.wage_type"><option value="">{{ t('wo.choose') }}</option><option v-for="w in wageTypes" :key="w" :value="w">{{ t(`wo.wageType.${w}`) }}</option></select>
                    <span v-if="form.errors.wage_type" class="zj-err">{{ form.errors.wage_type }}</span></label>
                <label class="zj-field">{{ t('wo.wageValue') }}<input :value="form.wage_value" inputmode="decimal" @input="num('wage_value', $event)"><span v-if="form.errors.wage_value" class="zj-err">{{ form.errors.wage_value }}</span></label>
                <label class="zj-field">{{ t('wo.allowedWastage') }}<input :value="form.allowed_wastage_percent" inputmode="decimal" @input="num('allowed_wastage_percent', $event)">
                    <span class="zj-hint">{{ t('wo.allowedWastageHelp') }}</span>
                    <span v-if="form.errors.allowed_wastage_percent" class="zj-err">{{ form.errors.allowed_wastage_percent }}</span></label>
                <label class="zj-field wo-wide">{{ t('wo.notes') }}<textarea v-model="form.notes" maxlength="500" rows="2"></textarea></label>
            </div>
            <div v-if="form.errors.work_order" class="zj-err">{{ form.errors.work_order }}</div>
            <button type="submit" class="zj-btn zj-btn--primary" :disabled="form.processing || !karigars.length">{{ form.processing ? t('wo.saving') : t('wo.save') }}</button>
        </form>
    </AppLayout>
</template>

<style scoped>
.wo-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin-bottom: 12px; }
.wo-wide { grid-column: 1 / -1; }
</style>
