<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import { useI18n } from '@/composables/useI18n';
import { confirmAsync } from '@/composables/useConfirm';

/**
 * WhatsApp Business (Meta Cloud API) connection — owner only. The access token is WRITE-ONLY: the server never sends
 * it back (only a masked Phone Number ID), so the token field always starts empty. Also manages the shop's saved
 * message templates (WhatsappTemplateController). Sending through the API is untested against the live provider.
 */
const props = defineProps({ configured: { type: Object, default: null }, templates: { type: Array, default: () => [] } });
const { t } = useI18n();

const cred = useForm({ phone_number_id: '', access_token: '', waba_id: '' });
const saveCred = () => cred.post(route('app.whatsappCredential.store'), { preserveScroll: true, onSuccess: () => cred.reset() });
const testF = useForm({ phone: '' });
const sendTest = () => testF.post(route('app.whatsappCredential.test'), { preserveScroll: true });
const toggle = () => router.patch(route('app.whatsappCredential.toggle'), { is_active: !props.configured.is_active }, { preserveScroll: true });
async function disconnect() {
    if (!(await confirmAsync(t('wa.disconnectConfirm')))) return;
    router.delete(route('app.whatsappCredential.destroy'), { preserveScroll: true });
}

const editing = ref(null); // null | 'new' | template id
const tpl = useForm({ label: '', send_type: 'text', template_name: '', language_code: 'bn', message: '' });
function openTemplate(row) {
    tpl.clearErrors();
    if (row) {
        editing.value = row.id;
        Object.assign(tpl, { label: row.label, send_type: row.send_type, template_name: row.template_name || '', language_code: row.language_code || 'bn', message: row.message || '' });
    } else {
        editing.value = 'new';
        Object.assign(tpl, { label: '', send_type: 'text', template_name: '', language_code: 'bn', message: '' });
    }
}
function saveTemplate() {
    const opts = { preserveScroll: true, onSuccess: () => { editing.value = null; } };
    if (editing.value === 'new') tpl.post(route('app.whatsappTemplates.store'), opts);
    else tpl.put(route('app.whatsappTemplates.update', editing.value), opts);
}
async function removeTemplate(row) {
    if (!(await confirmAsync(t('wa.deleteConfirm')))) return;
    router.delete(route('app.whatsappTemplates.destroy', row.id), { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('wa.title')" />
    <AppLayout :title="t('wa.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('wa.title') }}</h1><p>{{ t('wa.subtitle') }}</p></div>
            <Link class="zj-btn zj-btn--sm" :href="route('app.halkhata.index')">{{ t('nav.halkhata') }}</Link>
        </div>
        <p class="zj-alert">{{ t('wa.untested') }}</p>

        <div class="zj-card zj-card-b wa-sec">
            <p v-if="configured"><b>{{ t('wa.connected') }}</b> · {{ t('wa.phoneNumberId') }}: <span class="zj-num">{{ configured.masked_summary }}</span> · {{ configured.is_active ? t('wa.active') : t('wa.inactive') }}</p>
            <p v-else><b>{{ t('wa.notConnected') }}</b></p>
            <form class="wa-form" autocomplete="off" @submit.prevent="saveCred">
                <label>{{ t('wa.phoneNumberId') }}<input v-model="cred.phone_number_id" class="zj-field" inputmode="numeric"></label>
                <div v-if="cred.errors.phone_number_id" class="zj-alert" role="alert">{{ cred.errors.phone_number_id }}</div>
                <label>{{ t('wa.accessToken') }}<input v-model="cred.access_token" class="zj-field" type="password" autocomplete="new-password"></label>
                <p class="zj-muted">{{ t('wa.tokenHint') }}</p>
                <div v-if="cred.errors.access_token" class="zj-alert" role="alert">{{ cred.errors.access_token }}</div>
                <label>{{ t('wa.wabaId') }}<input v-model="cred.waba_id" class="zj-field"></label>
                <button class="zj-btn zj-btn--primary" type="submit" :disabled="cred.processing">{{ t('wa.save') }}</button>
            </form>
            <div v-if="configured" class="wa-row">
                <button type="button" class="zj-btn zj-btn--sm" @click="toggle">{{ configured.is_active ? t('wa.disable') : t('wa.enable') }}</button>
                <button type="button" class="zj-btn zj-btn--sm" @click="disconnect">{{ t('wa.disconnect') }}</button>
            </div>
            <form v-if="configured" class="wa-form" @submit.prevent="sendTest">
                <label>{{ t('wa.testPhone') }}<input v-model="testF.phone" class="zj-field" inputmode="tel"></label>
                <div v-if="testF.errors.phone" class="zj-alert" role="alert">{{ testF.errors.phone }}</div>
                <button class="zj-btn" type="submit" :disabled="testF.processing">{{ t('wa.test') }}</button>
            </form>
        </div>

        <div class="zj-card wa-sec">
            <div class="zj-card-h wa-row"><span>{{ t('wa.templates') }}</span><button type="button" class="zj-btn zj-btn--sm" @click="openTemplate(null)">{{ t('wa.add') }}</button></div>
            <div class="zj-card-b">
                <p class="zj-muted">{{ t('wa.templatesHint') }}</p>
                <div v-if="!templates.length" class="zj-empty">{{ t('wa.noTemplates') }}</div>
                <div v-else class="zj-tablewrap"><table class="zj-table">
                    <thead><tr><th>{{ t('wa.label') }}</th><th>{{ t('wa.sendType') }}</th><th>{{ t('wa.message') }}</th><th></th></tr></thead>
                    <tbody>
                        <tr v-for="row in templates" :key="row.id">
                            <td><b>{{ row.label }}</b></td>
                            <td>{{ t('wa.type.' + row.send_type) }}</td>
                            <td>{{ row.send_type === 'text' ? row.message : `${row.template_name} (${row.language_code || 'bn'})` }}</td>
                            <td class="wa-row">
                                <button type="button" class="zj-btn zj-btn--sm" @click="openTemplate(row)">{{ t('wa.edit') }}</button>
                                <button type="button" class="zj-btn zj-btn--sm" @click="removeTemplate(row)">{{ t('wa.delete') }}</button>
                            </td>
                        </tr>
                    </tbody>
                </table></div>
            </div>
        </div>

        <Sheet :model-value="editing !== null" :title="editing === 'new' ? t('wa.add') : t('wa.edit')" @update:model-value="editing = null">
            <form class="wa-form" @submit.prevent="saveTemplate">
                <label>{{ t('wa.label') }}<input v-model="tpl.label" class="zj-field" maxlength="100"></label>
                <div v-if="tpl.errors.label" class="zj-alert" role="alert">{{ tpl.errors.label }}</div>
                <label>{{ t('wa.sendType') }}
                    <select v-model="tpl.send_type" class="zj-select"><option value="text">{{ t('wa.type.text') }}</option><option value="template">{{ t('wa.type.template') }}</option></select>
                </label>
                <template v-if="tpl.send_type === 'template'">
                    <label>{{ t('wa.templateName') }}<input v-model="tpl.template_name" class="zj-field"></label>
                    <div v-if="tpl.errors.template_name" class="zj-alert" role="alert">{{ tpl.errors.template_name }}</div>
                    <label>{{ t('wa.languageCode') }}<input v-model="tpl.language_code" class="zj-field" maxlength="10"></label>
                </template>
                <template v-else>
                    <label>{{ t('wa.message') }}<textarea v-model="tpl.message" class="zj-field" rows="4" maxlength="1000"></textarea></label>
                    <div v-if="tpl.errors.message" class="zj-alert" role="alert">{{ tpl.errors.message }}</div>
                </template>
                <div class="wa-row">
                    <button class="zj-btn zj-btn--primary" type="submit" :disabled="tpl.processing">{{ t('wa.save') }}</button>
                    <button class="zj-btn" type="button" @click="editing = null">{{ t('wa.cancel') }}</button>
                </div>
            </form>
        </Sheet>
    </AppLayout>
</template>

<style scoped>
.wa-sec { margin-bottom: 16px; }
.wa-form { display: flex; flex-direction: column; gap: 10px; max-width: 520px; margin-top: 10px; }
.wa-row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; justify-content: space-between; }
</style>
