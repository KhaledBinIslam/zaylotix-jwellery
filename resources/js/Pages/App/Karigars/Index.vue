<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Pagination from '@/Components/Pagination.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { formatMoney, formatPlain } from '@/support/format';

/** Karigars (parties with the karigar role): gold still with each one and wages owed, both from the ledger (server). */
const props = defineProps({ karigars: Object, filters: Object, can: Object });
const { t, lang } = useI18n();
useFlashToast();
const money = (v) => (v === null || v === undefined ? '—' : formatMoney(v, { scale: 2, lang: lang.value }));
const f = reactive({ q: props.filters.q || '', inactive: !!props.filters.inactive });
function apply() {
    const q = {};
    if (f.q) q.q = f.q;
    if (f.inactive) q.inactive = 1;
    router.get(route('app.karigars.index'), q, { preserveState: true, replace: true });
}
const adding = ref(false);
const form = useForm({ name: '', name_en: '', phone: '', address: '', area: '', notes: '' });
function save() {
    form.post(route('app.karigars.store'), { preserveScroll: true, onSuccess: () => { form.reset(); adding.value = false; } });
}
</script>

<template>
    <Head :title="t('karigar.title')" />
    <AppLayout :title="t('karigar.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('karigar.title') }}</h1><p>{{ t('karigar.subtitle') }}</p></div>
            <div class="zj-actions">
                <button v-if="can.manage" type="button" class="zj-btn zj-btn--primary" @click="adding = !adding">{{ t('karigar.add') }}</button>
                <Link v-if="can.createOrder" :href="route('app.workOrders.create')" class="zj-btn">{{ t('karigar.newOrderFor') }}</Link>
            </div>
        </div>

        <form v-if="adding" class="zj-card zj-card-b kg-grid" @submit.prevent="save">
            <label class="zj-field">{{ t('karigar.name') }}<input v-model="form.name" maxlength="255" required><span v-if="form.errors.name" class="zj-err">{{ form.errors.name }}</span></label>
            <label class="zj-field">{{ t('karigar.nameEn') }}<input v-model="form.name_en" maxlength="255"></label>
            <label class="zj-field">{{ t('karigar.phone') }}<input v-model="form.phone" inputmode="tel" maxlength="20"><span v-if="form.errors.phone" class="zj-err">{{ form.errors.phone }}</span></label>
            <label class="zj-field">{{ t('karigar.area') }}<input v-model="form.area" maxlength="120"></label>
            <label class="zj-field">{{ t('karigar.address') }}<input v-model="form.address" maxlength="500"></label>
            <label class="zj-field">{{ t('karigar.notes') }}<input v-model="form.notes" maxlength="2000"></label>
            <div class="zj-actions">
                <button type="submit" class="zj-btn zj-btn--primary" :disabled="form.processing">{{ form.processing ? t('karigar.saving') : t('karigar.save') }}</button>
                <button type="button" class="zj-btn" @click="adding = false">{{ t('karigar.cancelForm') }}</button>
            </div>
        </form>

        <form class="zj-card zj-card-b kg-filters" role="search" @submit.prevent="apply">
            <label class="zj-field">{{ t('karigar.search') }}<input v-model="f.q" type="search" :placeholder="t('karigar.search')"></label>
            <label class="kg-check"><input v-model="f.inactive" type="checkbox"> {{ t('karigar.showInactive') }}</label>
            <button class="zj-btn" type="submit">{{ t('karigar.show') }}</button>
        </form>

        <div v-if="!karigars.data.length" class="zj-card zj-empty">{{ t('karigar.empty') }}</div>
        <div v-else class="zj-card zj-tablewrap">
            <table class="zj-table">
                <thead><tr>
                    <th>{{ t('karigar.name') }}</th><th>{{ t('karigar.goldWith') }}</th><th class="r">{{ t('karigar.wageOwed') }}</th><th class="r">{{ t('karigar.openOrders') }}</th>
                </tr></thead>
                <tbody>
                    <tr v-for="k in karigars.data" :key="k.id">
                        <td><Link :href="route('app.karigars.show', k.id)">{{ k.name }}</Link>
                            <span v-if="!k.is_active" class="zj-badge">{{ t('karigar.inactive') }}</span><br>
                            <span class="zj-num zj-muted">{{ k.phone || '' }}</span></td>
                        <td>
                            <span v-if="!k.gold.length" class="zj-muted">{{ t('karigar.noGold') }}</span>
                            <div v-for="g in k.gold" :key="g.purity"><b>{{ g.purity }}</b> · <WeightText :weight="g.fine" compact /></div>
                        </td>
                        <td class="r zj-num">{{ money(k.wage_owed) }}</td>
                        <td class="r zj-num">{{ formatPlain(String(k.open_orders), { lang }) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <Pagination :links="karigars.links" />
    </AppLayout>
</template>

<style scoped>
.kg-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin-bottom: 16px; }
.kg-filters { display: flex; flex-wrap: wrap; gap: 12px; align-items: flex-end; margin-bottom: 16px; }
.kg-filters .zj-field { flex: 1 1 200px; }
.kg-check { display: flex; gap: 6px; align-items: center; }
</style>
