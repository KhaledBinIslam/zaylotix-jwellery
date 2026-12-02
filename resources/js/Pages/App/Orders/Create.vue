<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightInput from '@/Components/ui/WeightInput.vue';
import { useI18n } from '@/composables/useI18n';

/**
 * Take a custom order. Weights stay WeightInput objects and dates strings; the server validates, converts and works out
 * the estimate at the approved rate of the day (the browser computes nothing).
 */
const props = defineProps({ today: String, preset: Object, purities: Array, workOrders: Array, maxPhotos: Number });
const { t, lang } = useI18n();

const newUuid = () => (globalThis.crypto?.randomUUID ? globalThis.crypto.randomUUID() : `${Date.now()}-${Math.random().toString(16).slice(2)}`);
const purityLabel = (p) => (lang.value === 'en' ? p.label_en : p.label_bn) || p.code;

const party = ref(props.preset || null);
const customerQ = ref('');
const customers = ref([]);
const notice = ref('');
async function findCustomer() {
    const q = customerQ.value.trim();
    if (!q) { customers.value = []; return; }
    try { customers.value = (await window.axios.get(route('app.orders.lookup'), { params: { customer: q } })).data.customers; } catch { notice.value = t('co.notFound'); }
}
function pickCustomer(c) { party.value = c; form.party_id = c.id; customers.value = []; customerQ.value = ''; }

const form = useForm({
    client_uuid: newUuid(),
    party_id: props.preset ? props.preset.id : '',
    description: '',
    design_notes: '',
    order_date: props.today,
    promised_date: '',
    purity_id: '',
    weight_min: { mode: 'gram', gram: '' },
    weight_max: { mode: 'gram', gram: '' },
    work_order_id: '',
    photos: [],
});
function pickPhotos(e) { form.photos = Array.from(e.target.files || []).slice(0, props.maxPhotos); }
function submit() { form.post(route('app.orders.store'), { forceFormData: true, preserveScroll: true }); }
const err = (k) => form.errors[k] || '';
</script>

<template>
    <Head :title="t('co.new')" />
    <AppLayout :title="t('co.new')">
        <div class="zj-pagehead">
            <div><h1>{{ t('co.new') }}</h1><p>{{ t('co.newHelp') }}</p></div>
            <div class="zj-actions"><Link :href="route('app.orders.index')" class="zj-btn">{{ t('co.back') }}</Link></div>
        </div>

        <form @submit.prevent="submit">
            <section class="zj-card zj-card-b">
                <div class="zj-card-h">{{ t('co.customer') }}</div>
                <div v-if="party"><b>{{ party.name }}</b> <span class="zj-num zj-muted">{{ party.phone || '' }}</span>
                    <button type="button" class="zj-btn zj-btn--sm" @click="party = null; form.party_id = ''">{{ t('co.customerClear') }}</button></div>
                <div v-else>
                    <input v-model="customerQ" type="search" autocomplete="off" :placeholder="t('co.customerSearch')" :aria-label="t('co.customerSearch')" @input="findCustomer">
                    <ul v-if="customers.length" class="co-list"><li v-for="c in customers" :key="c.id"><button type="button" class="zj-btn zj-btn--sm" @click="pickCustomer(c)">{{ c.name }} · <span class="zj-num">{{ c.phone }}</span></button></li></ul>
                    <p v-if="notice" class="zj-muted">{{ notice }}</p>
                </div>
                <div v-if="err('party_id')" class="zj-err">{{ err('party_id') }}</div>
            </section>

            <section class="zj-card zj-card-b">
                <div class="co-grid">
                    <label class="zj-field">{{ t('co.description') }}<input v-model="form.description" maxlength="500" required><span v-if="err('description')" class="zj-err">{{ err('description') }}</span></label>
                    <label class="zj-field">{{ t('co.orderDate') }}<input v-model="form.order_date" type="date" :max="today"><span v-if="err('order_date')" class="zj-err">{{ err('order_date') }}</span></label>
                    <label class="zj-field">{{ t('co.promisedDate') }} {{ t('co.optional') }}<input v-model="form.promised_date" type="date" :min="form.order_date"><span v-if="err('promised_date')" class="zj-err">{{ err('promised_date') }}</span></label>
                    <label class="zj-field">{{ t('co.purity') }} {{ t('co.optional') }}
                        <select v-model="form.purity_id"><option value="">{{ t('co.choose') }}</option><option v-for="p in purities" :key="p.id" :value="p.id">{{ purityLabel(p) }}</option></select>
                        <span v-if="err('purity_id')" class="zj-err">{{ err('purity_id') }}</span></label>
                    <WeightInput v-model="form.weight_min" :label="t('co.weightMin')" :error="err('weight_min')" />
                    <WeightInput v-model="form.weight_max" :label="t('co.weightMax')" :error="err('weight_max')" />
                    <label v-if="workOrders.length" class="zj-field">{{ t('co.workOrder') }} {{ t('co.optional') }}
                        <select v-model="form.work_order_id"><option value="">{{ t('co.none') }}</option><option v-for="w in workOrders" :key="w.id" :value="w.id">{{ w.number }} · {{ w.description }}</option></select>
                        <span v-if="err('work_order_id')" class="zj-err">{{ err('work_order_id') }}</span></label>
                </div>
                <label class="zj-field">{{ t('co.designNotes') }}<textarea v-model="form.design_notes" maxlength="1000" rows="3"></textarea><span v-if="err('design_notes')" class="zj-err">{{ err('design_notes') }}</span></label>
                <label class="zj-field">{{ t('co.photos') }}<input type="file" accept="image/*" multiple @change="pickPhotos">
                    <span class="zj-hint">{{ t('co.photosHelp', { max: String(maxPhotos) }) }}</span>
                    <span v-if="err('photos')" class="zj-err">{{ err('photos') }}</span></label>
                <div v-if="err('order')" class="zj-err">{{ err('order') }}</div>
                <button type="submit" class="zj-btn zj-btn--primary" :disabled="form.processing">{{ form.processing ? t('co.saving') : t('co.save') }}</button>
            </section>
        </form>
    </AppLayout>
</template>

<style scoped>
.co-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin-bottom: 12px; }
.co-list { list-style: none; padding: 0; margin: 8px 0 0; display: flex; flex-direction: column; gap: 6px; }
.zj-card { margin-bottom: 16px; }
</style>
