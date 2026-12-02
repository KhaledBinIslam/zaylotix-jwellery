<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import FormField from '@/Components/ui/FormField.vue';
import { addDaysIso, addMonthsIso, todayLocal } from '@/support/dates';
import { generatePassword } from '@/support/password';

const props = defineProps({ features: { type: Array, default: () => [] } });

// How long each plan runs by default. These only PROPOSE an expiry date — the administrator can type any other date.
const TRIAL_DAYS = 7;
const proposedExpiry = (plan, start) => (plan === 'trial' ? addDaysIso(start, TRIAL_DAYS) : addMonthsIso(start, plan === 'yearly' ? 12 : 1));

const start = todayLocal();
const form = useForm({
    name: '', name_en: '', phone: '', area: '', address: '', owner_name: '', lang: 'bn',
    plan: 'trial', account_type: 'trial', monthly_fee: '', staff_limit: '',
    subscription_start: start, subscription_expiry: proposedExpiry('trial', start),
    // The owner's first password is generated here (CSPRNG) and shown once; nothing ever defaults to a fixed value.
    owner_password: generatePassword(),
    features: [],
});

// keep the proposed expiry in step with plan/start until the administrator types their own date
const expiryEdited = ref(false);
watch(() => [form.plan, form.subscription_start], () => {
    if (!expiryEdited.value && form.subscription_start) form.subscription_expiry = proposedExpiry(form.plan, form.subscription_start);
});

const featuresByCategory = computed(() => {
    const groups = {};
    for (const f of props.features) (groups[f.category] ??= []).push(f);
    return groups;
});

const copied = ref(false);
async function copyPassword() {
    try {
        await navigator.clipboard.writeText(form.owner_password);
        copied.value = true;
        setTimeout(() => (copied.value = false), 2500);
    } catch {
        // clipboard blocked (insecure origin / permissions) — the password is visible in the box, so select it instead
        document.getElementById('owner_password')?.select();
    }
}

const submit = () => form.post(route('admin.shops.store'));
</script>

<template>
    <Head title="New business" />
    <AdminLayout active="shops">
        <div class="flex items-center gap-3 mb-6">
            <Link :href="route('admin.shops.index')" class="text-gray-500" aria-label="Back to businesses">←</Link>
            <h1 class="text-2xl font-bold">New business</h1>
        </div>

        <form class="bg-white border rounded-xl p-6 max-w-2xl space-y-5" @submit.prevent="submit">
            <section class="space-y-4">
                <h2 class="text-sm font-bold uppercase tracking-wide text-gray-400">Shop</h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <FormField label="Shop name (Bangla)" required :error="form.errors.name">
                        <input v-model="form.name" class="mt-1 w-full rounded-lg border-gray-300" autocomplete="off">
                    </FormField>
                    <FormField label="Shop name (English)" :error="form.errors.name_en">
                        <input v-model="form.name_en" class="mt-1 w-full rounded-lg border-gray-300" autocomplete="off">
                    </FormField>
                    <FormField label="Phone" hint="also the owner's login ID" required :error="form.errors.phone">
                        <input v-model="form.phone" inputmode="tel" class="mt-1 w-full rounded-lg border-gray-300" autocomplete="off">
                    </FormField>
                    <FormField label="Owner name" :error="form.errors.owner_name">
                        <input v-model="form.owner_name" class="mt-1 w-full rounded-lg border-gray-300" autocomplete="off">
                    </FormField>
                    <FormField label="Area" :error="form.errors.area">
                        <input v-model="form.area" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                    <FormField label="Language" :error="form.errors.lang">
                        <select v-model="form.lang" class="mt-1 w-full rounded-lg border-gray-300">
                            <option value="bn">বাংলা</option>
                            <option value="en">English</option>
                        </select>
                    </FormField>
                </div>
                <FormField label="Address" :error="form.errors.address">
                    <input v-model="form.address" class="mt-1 w-full rounded-lg border-gray-300">
                </FormField>
            </section>

            <section class="space-y-4">
                <h2 class="text-sm font-bold uppercase tracking-wide text-gray-400">Subscription</h2>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <FormField label="Plan" required :error="form.errors.plan">
                        <select v-model="form.plan" class="mt-1 w-full rounded-lg border-gray-300">
                            <option value="trial">Trial</option>
                            <option value="monthly">Monthly</option>
                            <option value="yearly">Yearly</option>
                        </select>
                    </FormField>
                    <FormField label="Account type" hint="only “Paid” counts as revenue" :error="form.errors.account_type">
                        <select v-model="form.account_type" class="mt-1 w-full rounded-lg border-gray-300">
                            <option value="paid">Paid</option>
                            <option value="trial">Trial</option>
                            <option value="demo">Demo</option>
                            <option value="internal">Internal</option>
                        </select>
                    </FormField>
                    <FormField label="Monthly fee (৳)" :error="form.errors.monthly_fee">
                        <input v-model="form.monthly_fee" inputmode="decimal" placeholder="0.00" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                    <FormField label="Starts" required :error="form.errors.subscription_start">
                        <input v-model="form.subscription_start" type="date" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                    <FormField label="Expires" required :error="form.errors.subscription_expiry">
                        <input v-model="form.subscription_expiry" type="date" class="mt-1 w-full rounded-lg border-gray-300" @input="expiryEdited = true">
                    </FormField>
                    <FormField label="Staff limit" hint="blank = default" :error="form.errors.staff_limit">
                        <input v-model="form.staff_limit" inputmode="numeric" placeholder="2" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                </div>
            </section>

            <section class="space-y-3">
                <h2 class="text-sm font-bold uppercase tracking-wide text-gray-400">Owner login</h2>
                <FormField label="First password" required :error="form.errors.owner_password">
                    <div class="mt-1 flex gap-2">
                        <input id="owner_password" v-model="form.owner_password" class="w-full rounded-lg border-gray-300 font-mono" autocomplete="off" spellcheck="false">
                        <button type="button" class="px-3 rounded-lg border text-sm font-semibold whitespace-nowrap" @click="form.owner_password = generatePassword()">New</button>
                        <button type="button" class="px-3 rounded-lg border text-sm font-semibold whitespace-nowrap" @click="copyPassword">{{ copied ? 'Copied ✓' : 'Copy' }}</button>
                    </div>
                </FormField>
                <p class="text-xs text-amber-700 bg-amber-50 rounded-lg p-3">
                    Copy this password and hand it to the owner <b>before saving</b> — only a one-way hash is stored, so it can never be shown again
                    (a super administrator can set a new one later). The owner signs in with the shop phone number above.
                </p>
            </section>

            <section>
                <h2 class="text-sm font-bold uppercase tracking-wide text-gray-400 mb-2">Packages &amp; features</h2>
                <p v-if="!features.length" class="text-sm text-gray-500">No optional features exist yet. Everything in the core product is available to every business.</p>
                <div v-else class="border rounded-lg p-4 space-y-3">
                    <div v-for="(list, category) in featuresByCategory" :key="category">
                        <div class="text-xs font-bold uppercase text-gray-400 mb-1.5">{{ category }}</div>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                            <label v-for="f in list" :key="f.id" class="flex items-start gap-2 text-sm p-2 rounded-lg hover:bg-gray-50 cursor-pointer">
                                <input v-model="form.features" type="checkbox" :value="f.key" class="mt-0.5">
                                <span>
                                    <span class="font-medium block">
                                        {{ f.label_en }} <span class="text-gray-400">({{ f.label_bn }})</span>
                                        <span v-if="Number(f.monthly_price) > 0" class="ml-1 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-emerald-100 text-emerald-700">৳{{ f.monthly_price }}/mo</span>
                                    </span>
                                    <span v-if="f.description" class="text-xs text-gray-400">{{ f.description }}</span>
                                </span>
                            </label>
                        </div>
                    </div>
                </div>
                <div v-if="form.errors.features" class="text-rose-600 text-xs mt-1" role="alert">{{ form.errors.features }}</div>
            </section>

            <button class="w-full py-3 rounded-lg bg-brand-purple text-white font-bold disabled:opacity-60" :disabled="form.processing">
                {{ form.processing ? 'Creating…' : 'Create business' }}
            </button>
        </form>
    </AdminLayout>
</template>
