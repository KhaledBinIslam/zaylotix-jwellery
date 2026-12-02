<script setup>
import { Head, useForm, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';

const props = defineProps({ setting: Object });

const preview = ref(null);
const form = useForm({ logo: null });
const reminderForm = useForm({ reminder_days: props.setting.reminder_days });

const saveReminderDays = () => reminderForm.patch(route('admin.siteSettings.reminderDays'), { preserveScroll: true });

function pickFile(e) {
    const file = e.target.files[0];
    if (!file) return;
    form.logo = file;
    preview.value = URL.createObjectURL(file);
}

function upload() {
    form.post(route('admin.siteSettings.update'), {
        forceFormData: true,
        onSuccess: () => { form.reset(); preview.value = null; },
    });
}

function remove() {
    if (!confirm('Remove the platform logo? The admin console will fall back to the default Zaylotix mark.')) return;
    router.delete(route('admin.siteSettings.destroy'));
}
</script>

<template>
    <Head title="Site Settings" />
    <AdminLayout active="siteSettings">
        <div class="mb-6">
            <h1 class="text-2xl font-bold">Site Settings</h1>
            <p class="text-sm text-gray-500 mt-1">Platform-wide settings for this admin console.</p>
        </div>

        <div class="bg-white border rounded-xl p-6 max-w-lg">
            <h2 class="font-semibold text-gray-900 mb-1">Platform logo</h2>
            <p class="text-sm text-gray-500 mb-4">Shown at the top of this admin console's sidebar.</p>

            <div class="flex items-center gap-5 mb-5">
                <div class="w-20 h-20 rounded-lg border flex items-center justify-center bg-gray-50 overflow-hidden shrink-0">
                    <img v-if="preview || setting.logo_url" :src="preview || setting.logo_url" alt="Platform logo" class="max-w-full max-h-full object-contain">
                    <span v-else class="text-gray-400 text-xs text-center px-2">No logo</span>
                </div>
                <div class="text-sm text-gray-500">
                    <div v-if="setting.logo_url">A custom logo is set.</div>
                    <div v-else>Not set — the default Zaylotix mark is shown.</div>
                </div>
            </div>

            <label class="block text-sm font-medium text-gray-700 mb-1" for="logo-file">Upload a new logo</label>
            <input id="logo-file" type="file" accept="image/png,image/jpeg,image/webp" class="text-sm w-full mb-1" @change="pickFile">
            <div class="text-xs text-gray-400 mb-3">PNG, JPG or WebP, up to 1 MB. A transparent background looks best.</div>
            <div v-if="form.errors.logo" class="text-rose-600 text-xs mb-3" role="alert">{{ form.errors.logo }}</div>

            <div class="flex gap-2">
                <button class="px-4 py-2 rounded-lg bg-brand-purple text-white font-semibold text-sm disabled:opacity-60" :disabled="!form.logo || form.processing" @click="upload">
                    {{ form.processing ? 'Uploading…' : 'Upload' }}
                </button>
                <button v-if="setting.logo_url" class="px-4 py-2 rounded-lg border border-rose-200 text-rose-600 font-semibold text-sm" @click="remove">Remove</button>
            </div>
        </div>

        <div class="bg-white border rounded-xl p-6 max-w-lg mt-6">
            <h2 class="font-semibold text-gray-900 mb-1">Subscription reminder</h2>
            <p class="text-sm text-gray-500 mb-4">How many days before a business's subscription or trial ends the daily reminder notification starts. It runs once a day at 08:00.</p>

            <label class="block text-sm font-medium text-gray-700 mb-1" for="reminder-days">Days before expiry</label>
            <div class="flex items-center gap-2">
                <input id="reminder-days" v-model.number="reminderForm.reminder_days" type="number" min="1" max="30" class="border rounded-lg px-3 py-2 text-sm w-24">
                <button class="px-4 py-2 rounded-lg bg-brand-purple text-white font-semibold text-sm disabled:opacity-60" :disabled="reminderForm.processing" @click="saveReminderDays">
                    {{ reminderForm.processing ? 'Saving…' : 'Save' }}
                </button>
            </div>
            <div v-if="reminderForm.errors.reminder_days" class="text-rose-600 text-xs mt-2" role="alert">{{ reminderForm.errors.reminder_days }}</div>
        </div>
    </AdminLayout>
</template>
