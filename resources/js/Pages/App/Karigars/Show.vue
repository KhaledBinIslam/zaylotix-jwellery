<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { formatMoney, formatPlain } from '@/support/format';

/** One karigar: gold still with them per purity and wages owed (ledger, server), and their work orders. */
const props = defineProps({ karigar: Object, gold: Array, wageOwed: String, orders: Array, can: Object });
const { t, lang } = useI18n();
useFlashToast();
const money = (v) => (v === null || v === undefined ? '—' : formatMoney(v, { scale: 2, lang: lang.value }));
const plain = (v) => formatPlain(v ?? '', { lang: lang.value });
const editing = ref(false);
const form = useForm({
    name: props.karigar.name, name_en: props.karigar.name_en || '', phone: props.karigar.phone || '', address: props.karigar.address || '',
    area: props.karigar.area || '', notes: props.karigar.notes || '', is_active: props.karigar.is_active,
});
function save() {
    form.put(route('app.karigars.update', props.karigar.id), { preserveScroll: true, onSuccess: () => { editing.value = false; } });
}
</script>

<template>
    <Head :title="karigar.name" />
    <AppLayout :title="t('karigar.title')">
        <div class="zj-pagehead">
            <div>
                <h1>{{ karigar.name }} <span v-if="!karigar.is_active" class="zj-badge">{{ t('karigar.inactive') }}</span></h1>
                <p><span class="zj-num">{{ karigar.phone || '' }}</span><span v-if="karigar.area"> · {{ karigar.area }}</span></p>
            </div>
            <div class="zj-actions">
                <Link :href="route('app.karigars.index')" class="zj-btn">{{ t('karigar.back') }}</Link>
                <button v-if="can.manage" type="button" class="zj-btn" @click="editing = !editing">{{ t('karigar.edit') }}</button>
                <Link v-if="can.manage && karigar.is_active" :href="route('app.workOrders.create', { karigar: karigar.id })" class="zj-btn zj-btn--primary">{{ t('karigar.newOrderFor') }}</Link>
            </div>
        </div>

        <form v-if="editing" class="zj-card zj-card-b kg-grid" @submit.prevent="save">
            <label class="zj-field">{{ t('karigar.name') }}<input v-model="form.name" maxlength="255" required><span v-if="form.errors.name" class="zj-err">{{ form.errors.name }}</span></label>
            <label class="zj-field">{{ t('karigar.nameEn') }}<input v-model="form.name_en" maxlength="255"></label>
            <label class="zj-field">{{ t('karigar.phone') }}<input v-model="form.phone" inputmode="tel" maxlength="20"><span v-if="form.errors.phone" class="zj-err">{{ form.errors.phone }}</span></label>
            <label class="zj-field">{{ t('karigar.area') }}<input v-model="form.area" maxlength="120"></label>
            <label class="zj-field">{{ t('karigar.address') }}<input v-model="form.address" maxlength="500"></label>
            <label class="zj-field">{{ t('karigar.notes') }}<input v-model="form.notes" maxlength="2000"></label>
            <label class="kg-check"><input v-model="form.is_active" type="checkbox"> {{ t('karigar.active') }}</label>
            <div class="zj-actions"><button type="submit" class="zj-btn zj-btn--primary" :disabled="form.processing">{{ t('karigar.save') }}</button></div>
        </form>

        <div class="kg-cards">
            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ t('karigar.goldWith') }}</div>
                <p class="zj-hint">{{ t('karigar.goldWithHelp') }}</p>
                <p v-if="!gold.length" class="zj-muted">{{ t('karigar.noGold') }}</p>
                <table v-else class="zj-table">
                    <thead><tr><th>{{ t('karigar.purity') }}</th><th class="r">{{ t('karigar.weight') }}</th><th class="r">{{ t('karigar.fine') }}</th></tr></thead>
                    <tbody><tr v-for="g in gold" :key="g.purity"><td>{{ g.purity }}</td><td class="r"><WeightText :weight="g.weight" /></td><td class="r"><WeightText :weight="g.fine" /></td></tr></tbody>
                </table>
            </section>
            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ t('karigar.wageOwed') }}</div>
                <p class="kg-big zj-num">{{ money(wageOwed) }}</p>
            </section>
        </div>

        <section class="zj-card zj-tablewrap">
            <div class="zj-card-h">{{ t('karigar.orders') }}</div>
            <p v-if="!orders.length" class="zj-empty">{{ t('wo.empty') }}</p>
            <table v-else class="zj-table">
                <thead><tr><th>{{ t('wo.number') }}</th><th>{{ t('wo.description') }}</th><th>{{ t('wo.orderDate') }}</th><th class="r">{{ t('wo.issued') }}</th><th class="r">{{ t('wo.remaining') }}</th><th class="r">{{ t('wo.wastage') }}</th><th class="r">{{ t('wo.wageDue') }}</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="o in orders" :key="o.id">
                        <td><Link :href="route('app.workOrders.show', o.id)" class="zj-num">{{ o.number }}</Link></td>
                        <td>{{ o.description }}</td>
                        <td class="zj-num">{{ plain(o.order_date) }}</td>
                        <td class="r"><WeightText :weight="o.issued_fine" compact /></td>
                        <td class="r"><WeightText :weight="o.remaining_fine" compact /></td>
                        <td class="r zj-num"><span v-if="o.wastage_percent !== null" :class="o.over_limit ? 'zj-badge is-warn' : ''">{{ plain(o.wastage_percent) }}%</span><span v-else>—</span></td>
                        <td class="r zj-num">{{ money(o.wage_due) }}</td>
                        <td><span class="zj-badge">{{ t(`wo.status.${o.status}`) }}</span></td>
                    </tr>
                </tbody>
            </table>
        </section>
    </AppLayout>
</template>

<style scoped>
.kg-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin-bottom: 16px; }
.kg-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px; margin-bottom: 16px; }
.kg-check { display: flex; gap: 6px; align-items: center; }
.kg-big { font-size: 24px; font-weight: 700; margin: 8px 0 0; }
</style>
