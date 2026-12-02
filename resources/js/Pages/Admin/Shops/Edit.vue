<script setup>
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import FormField from '@/Components/ui/FormField.vue';
import { addMonthsIso, isPast, todayLocal } from '@/support/dates';
import { generatePassword } from '@/support/password';

const props = defineProps({
    shop: Object,
    features: { type: Array, default: () => [] },
    shopFeatureKeys: { type: Array, default: () => [] },
    branches: { type: Array, default: null },
    parentShopInfo: { type: Object, default: null },
    ambassadors: { type: Array, default: null },
    currentAmbassadorId: { type: Number, default: null },
    isSuperAdmin: Boolean,
    owner: { type: Object, default: null },
});

const isBranch = computed(() => Boolean(props.shop.parent_shop_id));

const form = useForm({
    name: props.shop.name, name_en: props.shop.name_en ?? '', phone: props.shop.phone, area: props.shop.area ?? '',
    address: props.shop.address ?? '', owner_name: props.shop.owner_name ?? '', lang: props.shop.lang,
    plan: props.shop.plan, account_type: props.shop.account_type, status: props.shop.status,
    monthly_fee: props.shop.monthly_fee ?? '', staff_limit: props.shop.staff_limit ?? '',
    subscription_start: props.shop.subscription_start ?? '', subscription_expiry: props.shop.subscription_expiry ?? '',
    billing_follows_parent: Boolean(props.shop.billing_follows_parent),
    features: [...props.shopFeatureKeys],
});

// Shop::isActive() — what the list's Active/Inactive pill and every sign-in check read — needs BOTH status = active
// AND an expiry that has not passed. Saving "Active" with a past expiry would otherwise look like the save did
// nothing; the server moves the expiry forward one month in that case, and this makes that visible beforehand.
const willAutoExtend = computed(() => form.status === 'active' && isPast(form.subscription_expiry));

const featuresByCategory = computed(() => {
    const groups = {};
    for (const f of props.features) (groups[f.category] ??= []).push(f);
    return groups;
});

const submit = () => form.put(route('admin.shops.update', props.shop.id));

// --- ambassador (own endpoint, so saving it can never touch plan/features and vice versa) ---
const ambassadorForm = useForm({
    brought_by_ambassador_id: props.shop.brought_by_ambassador_id ?? null,
    current_ambassador_id: props.currentAmbassadorId,
});
const saveAmbassador = () => ambassadorForm.post(route('admin.shops.ambassador', props.shop.id), { preserveScroll: true });

// --- owner sign-in reset (super administrator only; the existing password is never shown or returned) ---
const ownerForm = useForm({ phone: props.owner?.phone ?? '', email: props.owner?.email ?? '', password: '' });
function saveOwnerCredentials() {
    if (!confirm(`Change the sign-in details of ${props.shop.name}'s owner?`)) return;
    ownerForm.patch(route('admin.shops.ownerCredentials', props.shop.id), {
        preserveScroll: true,
        onSuccess: () => ownerForm.reset('password'),
    });
}

// --- add a branch (main shops only). A branch bills on its own subscription unless told to follow its parent. ---
const today = todayLocal();
const branchForm = useForm({
    name: '', area: '', phone: '', plan: 'monthly', monthly_fee: '',
    subscription_start: today, subscription_expiry: addMonthsIso(today, 1),
});
const createBranch = () => branchForm.post(route('admin.shops.branches.store', props.shop.id), {
    preserveScroll: true,
    onSuccess: () => branchForm.reset(),
});
</script>

<template>
    <Head :title="`Edit ${shop.name}`" />
    <AdminLayout active="shops">
        <div class="flex items-center justify-between gap-3 mb-6">
            <div class="flex items-center gap-3 min-w-0">
                <Link :href="route('admin.shops.index')" class="text-gray-500" aria-label="Back to businesses">←</Link>
                <h1 class="text-2xl font-bold truncate">Edit {{ shop.name }}</h1>
                <span v-if="isBranch" class="px-2 py-0.5 rounded-full text-xs font-semibold bg-sky-100 text-sky-700">Branch</span>
            </div>
            <Link :href="route('admin.shops.show', shop.id)" class="px-3 py-1.5 rounded-lg border text-sm font-semibold whitespace-nowrap">Details</Link>
        </div>

        <form class="bg-white border rounded-xl p-6 max-w-2xl space-y-5" @submit.prevent="submit">
            <section class="space-y-4">
                <h2 class="text-sm font-bold uppercase tracking-wide text-gray-400">Shop</h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <FormField label="Shop name (Bangla)" required :error="form.errors.name">
                        <input v-model="form.name" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                    <FormField label="Shop name (English)" :error="form.errors.name_en">
                        <input v-model="form.name_en" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                    <FormField label="Phone" required :error="form.errors.phone">
                        <input v-model="form.phone" inputmode="tel" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                    <FormField label="Owner name" :error="form.errors.owner_name">
                        <input v-model="form.owner_name" class="mt-1 w-full rounded-lg border-gray-300">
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
                    <FormField label="Status" required :error="form.errors.status">
                        <select v-model="form.status" class="mt-1 w-full rounded-lg border-gray-300">
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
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
                </div>

                <label v-if="isBranch && parentShopInfo" class="flex items-start gap-2 text-sm text-gray-600">
                    <input v-model="form.billing_follows_parent" type="checkbox" class="rounded mt-0.5">
                    <span>Bill this branch on <b>{{ parentShopInfo.name }}</b>'s subscription (the dates below are then not used).</span>
                </label>
                <div v-if="form.billing_follows_parent && parentShopInfo" class="text-xs text-emerald-700 bg-emerald-50 rounded-lg p-2">
                    Follows <b>{{ parentShopInfo.name }}</b>, whose subscription ends <b>{{ parentShopInfo.subscription_expiry }}</b>. Renew it from that business's own edit page.
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4" :class="{ 'opacity-40 pointer-events-none': form.billing_follows_parent }">
                    <FormField label="Starts" required :error="form.errors.subscription_start">
                        <input v-model="form.subscription_start" type="date" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                    <FormField label="Expires" required :error="form.errors.subscription_expiry">
                        <input v-model="form.subscription_expiry" type="date" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                </div>
                <div v-if="willAutoExtend && !form.billing_follows_parent" class="text-xs text-amber-700 bg-amber-50 rounded-lg p-2">
                    This expiry date has already passed. Saving as <b>Active</b> will extend it by one month; otherwise the business keeps showing as Inactive.
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <FormField label="Monthly fee (৳)" :error="form.errors.monthly_fee">
                        <input v-model="form.monthly_fee" inputmode="decimal" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                    <FormField label="Staff limit" hint="blank = default" :error="form.errors.staff_limit">
                        <input v-model="form.staff_limit" inputmode="numeric" placeholder="2" class="mt-1 w-full rounded-lg border-gray-300">
                    </FormField>
                </div>
            </section>

            <section>
                <h2 class="text-sm font-bold uppercase tracking-wide text-gray-400 mb-2">Packages &amp; features</h2>
                <p v-if="!features.length" class="text-sm text-gray-500">No optional features exist yet.</p>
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
                <p v-if="!isBranch" class="text-xs text-gray-400 mt-2">A feature newly granted to a main business is also granted to its branches. Removing one never removes it from a branch.</p>
            </section>

            <button class="w-full py-3 rounded-lg bg-brand-purple text-white font-bold disabled:opacity-60" :disabled="form.processing">
                {{ form.processing ? 'Saving…' : 'Save changes' }}
            </button>
        </form>

        <form v-if="ambassadors" class="bg-white border rounded-xl p-6 max-w-2xl mt-6 space-y-3" @submit.prevent="saveAmbassador">
            <h2 class="text-lg font-bold">🤝 Ambassador</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <FormField label="Brought by" hint="set once; correcting later is fine">
                    <select v-model="ambassadorForm.brought_by_ambassador_id" class="mt-1 w-full rounded-lg border-gray-300">
                        <option :value="null">— none —</option>
                        <option v-for="a in ambassadors" :key="a.id" :value="a.id">{{ a.name }}{{ a.employee_id ? ' — ' + a.employee_id : '' }}</option>
                    </select>
                </FormField>
                <FormField label="Currently assigned" hint="reassignable any time">
                    <select v-model="ambassadorForm.current_ambassador_id" class="mt-1 w-full rounded-lg border-gray-300">
                        <option :value="null">— none —</option>
                        <option v-for="a in ambassadors" :key="a.id" :value="a.id">{{ a.name }}{{ a.employee_id ? ' — ' + a.employee_id : '' }}</option>
                    </select>
                </FormField>
            </div>
            <button class="px-4 py-2 rounded-lg bg-brand-purple text-white text-sm font-bold disabled:opacity-60" :disabled="ambassadorForm.processing">
                {{ ambassadorForm.processing ? 'Saving…' : 'Save ambassador' }}
            </button>
        </form>

        <form v-if="isSuperAdmin && owner" class="bg-white border rounded-xl p-6 max-w-2xl mt-6 space-y-3" @submit.prevent="saveOwnerCredentials">
            <h2 class="text-lg font-bold">🔑 Owner sign-in</h2>
            <p class="text-xs text-gray-500">For an owner who is locked out. The current password is never shown. Leave the password blank to keep it. Every change is written to the audit log.</p>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <FormField label="Phone (login ID)" required :error="ownerForm.errors.phone">
                    <input v-model="ownerForm.phone" inputmode="tel" class="mt-1 w-full rounded-lg border-gray-300">
                </FormField>
                <FormField label="Email" hint="optional" :error="ownerForm.errors.email">
                    <input v-model="ownerForm.email" type="email" class="mt-1 w-full rounded-lg border-gray-300">
                </FormField>
            </div>
            <FormField label="New password" hint="blank = unchanged" :error="ownerForm.errors.password">
                <div class="mt-1 flex gap-2">
                    <input v-model="ownerForm.password" class="w-full rounded-lg border-gray-300 font-mono" autocomplete="off" spellcheck="false" placeholder="at least 12 characters">
                    <button type="button" class="px-3 rounded-lg border text-sm font-semibold whitespace-nowrap" @click="ownerForm.password = generatePassword()">Generate</button>
                </div>
            </FormField>
            <button class="px-4 py-2 rounded-lg bg-brand-purple text-white text-sm font-bold disabled:opacity-60" :disabled="ownerForm.processing">
                {{ ownerForm.processing ? 'Saving…' : 'Save owner sign-in' }}
            </button>
        </form>

        <div v-if="branches" class="bg-white border rounded-xl p-6 max-w-2xl mt-6">
            <h2 class="text-lg font-bold mb-3">Branches</h2>
            <div v-for="b in branches" :key="b.id" class="flex items-center justify-between py-2 border-b last:border-0">
                <div>
                    <div class="font-medium">🏬 {{ b.name }}</div>
                    <div class="text-xs text-gray-400">{{ b.area || '—' }} • {{ b.status }}</div>
                </div>
                <Link :href="route('admin.shops.edit', b.id)" class="text-brand-purple-600 text-sm">Edit →</Link>
            </div>
            <div v-if="!branches.length" class="text-sm text-gray-400 mb-3">No branches yet.</div>

            <form class="mt-4 pt-4 border-t space-y-3" @submit.prevent="createBranch">
                <div class="text-sm font-semibold text-gray-600">+ Add a branch</div>
                <p class="text-xs text-gray-400">A branch shares the business's owner, customers, ledgers and rates, and holds its own stock and cash drawer, starting at zero.</p>
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <FormField label="Branch name" required :error="branchForm.errors.name">
                        <input v-model="branchForm.name" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    </FormField>
                    <FormField label="Area" :error="branchForm.errors.area">
                        <input v-model="branchForm.area" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    </FormField>
                    <FormField label="Phone" required :error="branchForm.errors.phone">
                        <input v-model="branchForm.phone" inputmode="tel" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    </FormField>
                    <FormField label="Plan" required :error="branchForm.errors.plan">
                        <select v-model="branchForm.plan" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                            <option value="trial">Trial</option>
                            <option value="monthly">Monthly</option>
                            <option value="yearly">Yearly</option>
                        </select>
                    </FormField>
                    <FormField label="Monthly fee (৳)" :error="branchForm.errors.monthly_fee">
                        <input v-model="branchForm.monthly_fee" inputmode="decimal" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    </FormField>
                    <div></div>
                    <FormField label="Starts" required :error="branchForm.errors.subscription_start">
                        <input v-model="branchForm.subscription_start" type="date" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    </FormField>
                    <FormField label="Expires" required :error="branchForm.errors.subscription_expiry">
                        <input v-model="branchForm.subscription_expiry" type="date" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                    </FormField>
                </div>
                <button class="px-4 py-2 rounded-lg bg-brand-purple text-white text-sm font-bold disabled:opacity-60" :disabled="branchForm.processing">
                    {{ branchForm.processing ? 'Creating…' : 'Create branch' }}
                </button>
            </form>
        </div>
    </AdminLayout>
</template>
