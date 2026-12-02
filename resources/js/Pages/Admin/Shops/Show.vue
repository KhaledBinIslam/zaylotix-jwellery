<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';

const props = defineProps({
    shop: Object,
    users: { type: Array, default: () => [] },
    subscription: { type: Object, required: true },
    hasFinancialHistory: Boolean,
    isSuperAdmin: Boolean,
});

const isBranch = computed(() => Boolean(props.shop.parent_shop_id));

function impersonate() {
    if (!confirm(`Sign in as ${props.shop.name}'s owner? This is written to the audit log.`)) return;
    router.post(route('admin.impersonate.start', props.shop.id));
}

function toggleStatus() {
    const deactivating = props.shop.status === 'active';
    if (!confirm(`${deactivating ? 'Deactivate' : 'Activate'} "${props.shop.name}"?${deactivating ? ' Its users will be signed out and unable to sign in again.' : ''}`)) return;
    router.post(route('admin.shops.toggleStatus', props.shop.id), {}, { preserveScroll: true });
}

// a message straight to this business owner's notification bell
const notifyForm = useForm({ shop_id: props.shop.id, message: '' });
const sendNotification = () => notifyForm.post(route('admin.notifications.store'), {
    preserveScroll: true,
    onSuccess: () => notifyForm.reset('message'),
});

// Deleting a business is irreversible, so it takes more than a confirm() dialog: the exact name must be typed.
const dangerOpen = ref(false);
const deleteForm = useForm({ confirm_name: '' });
const destroyShop = () => deleteForm.delete(route('admin.shops.destroy', props.shop.id));

const money = (v) => (v === null || v === undefined || v === '' ? '—' : `৳${v}`);
</script>

<template>
    <Head :title="shop.name" />
    <AdminLayout active="shops">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
            <div class="flex items-center gap-3 min-w-0">
                <Link :href="route('admin.shops.index')" class="text-gray-500" aria-label="Back to businesses">←</Link>
                <h1 class="text-2xl font-bold truncate">{{ shop.name }}</h1>
                <span class="px-2 py-0.5 rounded-full text-xs font-semibold" :class="isBranch ? 'bg-sky-100 text-sky-700' : 'bg-gray-100 text-gray-600'">{{ isBranch ? 'Branch' : 'Main business' }}</span>
                <span class="px-2 py-0.5 rounded-full text-xs font-semibold" :class="subscription.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'">{{ subscription.is_active ? 'Active' : 'Inactive' }}</span>
            </div>
            <div class="flex gap-2">
                <button class="px-3 py-1.5 rounded-lg bg-brand-purple-50 text-brand-purple-700 text-sm font-semibold" @click="impersonate">🕵 View as owner</button>
                <Link :href="route('admin.shops.edit', shop.id)" class="px-3 py-1.5 rounded-lg border text-sm font-semibold">✏ Edit</Link>
            </div>
        </div>

        <p class="text-xs text-gray-500 mb-4 max-w-2xl">
            This is a support view: structure, subscription and sign-in accounts only. A business's gold, money and customer records are never listed or editable
            from here — to investigate one, sign in as the owner (it is written to the audit log).
        </p>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 mb-6">
            <div class="bg-white border rounded-xl p-5">
                <div class="font-bold mb-3">Subscription</div>
                <dl class="grid grid-cols-[8rem_1fr] gap-y-1.5 text-sm">
                    <dt class="text-gray-500">Plan</dt><dd class="capitalize">{{ shop.plan }}</dd>
                    <dt class="text-gray-500">Account type</dt><dd class="capitalize">{{ shop.account_type }}</dd>
                    <dt class="text-gray-500">Monthly fee</dt><dd>{{ money(shop.monthly_fee) }}</dd>
                    <dt class="text-gray-500">Expires</dt>
                    <dd>
                        {{ subscription.expiry || '—' }}
                        <span v-if="subscription.days_left !== null" class="text-xs ml-1" :class="subscription.days_left < 3 ? 'text-rose-600' : 'text-gray-400'">({{ subscription.days_left }} days left)</span>
                        <span v-if="subscription.follows_parent" class="block text-xs text-gray-400">Billed with its main business</span>
                    </dd>
                    <dt class="text-gray-500">Staff limit</dt><dd>{{ shop.staff_limit ?? 'default' }}</dd>
                </dl>
            </div>
            <div class="bg-white border rounded-xl p-5">
                <div class="font-bold mb-3">Business</div>
                <dl class="grid grid-cols-[8rem_1fr] gap-y-1.5 text-sm">
                    <dt class="text-gray-500">Phone</dt><dd>{{ shop.phone }}</dd>
                    <dt class="text-gray-500">Owner</dt><dd>{{ shop.owner_name || '—' }}</dd>
                    <dt class="text-gray-500">Area</dt><dd>{{ shop.area || '—' }}</dd>
                    <dt class="text-gray-500">Address</dt><dd>{{ shop.address || '—' }}</dd>
                    <dt class="text-gray-500">Language</dt><dd>{{ shop.lang === 'bn' ? 'বাংলা' : 'English' }}</dd>
                    <dt class="text-gray-500">Created</dt><dd>{{ String(shop.created_at).slice(0, 10) }}</dd>
                </dl>
            </div>
        </div>

        <div v-if="shop.branches?.length" class="bg-white border rounded-xl p-5 mb-6">
            <div class="font-bold mb-3">Branches</div>
            <div v-for="b in shop.branches" :key="b.id" class="flex items-center justify-between py-1.5 border-b last:border-0 text-sm">
                <Link :href="route('admin.shops.show', b.id)" class="font-medium hover:underline">🏬 {{ b.name }}</Link>
                <span class="text-xs text-gray-400">{{ b.area || '—' }} • {{ b.status }}</span>
            </div>
        </div>

        <div class="bg-white border rounded-xl p-5 mb-6 overflow-x-auto">
            <div class="font-bold mb-3">Sign-in accounts ({{ users.length }})</div>
            <table class="w-full text-sm">
                <thead class="text-xs uppercase text-gray-400 text-left">
                    <tr><th class="py-1 pr-3">Name</th><th class="py-1 pr-3">Phone</th><th class="py-1 pr-3">Email</th><th class="py-1 pr-3">Role</th><th class="py-1">Added</th></tr>
                </thead>
                <tbody>
                    <tr v-for="u in users" :key="u.id" class="border-t">
                        <td class="py-1.5 pr-3 font-medium">{{ u.name }}</td>
                        <td class="py-1.5 pr-3">{{ u.phone || '—' }}</td>
                        <td class="py-1.5 pr-3">{{ u.email || '—' }}</td>
                        <td class="py-1.5 pr-3 capitalize">{{ u.role }}</td>
                        <td class="py-1.5">{{ String(u.created_at).slice(0, 10) }}</td>
                    </tr>
                </tbody>
            </table>
            <div v-if="!users.length" class="text-sm text-gray-400">No accounts.</div>
        </div>

        <div v-if="shop.features?.length" class="bg-white border rounded-xl p-5 mb-6">
            <div class="font-bold mb-3">Enabled features</div>
            <div class="flex flex-wrap gap-2">
                <span v-for="f in shop.features" :key="f.id" class="px-2.5 py-1 rounded-full text-xs font-semibold bg-brand-purple-50 text-brand-purple-700">{{ f.label_en }}</span>
            </div>
        </div>

        <div class="bg-white border rounded-xl p-5 mb-6">
            <div class="font-bold mb-1">📢 Send a notification</div>
            <p class="text-sm text-gray-500 mb-3">Appears in this business owner's notification bell.</p>
            <form class="flex items-end gap-2" @submit.prevent="sendNotification">
                <div class="flex-1">
                    <label class="sr-only" for="notify-message">Message</label>
                    <textarea id="notify-message" v-model="notifyForm.message" rows="2" placeholder="Message to the owner" class="w-full rounded-lg border-gray-300 text-sm"></textarea>
                    <div v-if="notifyForm.errors.message" class="text-rose-600 text-xs mt-1" role="alert">{{ notifyForm.errors.message }}</div>
                </div>
                <button class="px-4 py-2 rounded-lg bg-brand-purple text-white text-sm font-semibold h-fit disabled:opacity-60" :disabled="notifyForm.processing">
                    {{ notifyForm.processing ? 'Sending…' : 'Send' }}
                </button>
            </form>
        </div>

        <div class="bg-rose-50 border border-rose-200 rounded-xl p-5">
            <div class="font-bold text-rose-700 mb-1">⚠ Deactivate or delete</div>

            <template v-if="hasFinancialHistory">
                <p class="text-sm text-rose-700 mb-3">
                    Records have been kept for this business (subscription payments, audit log, gold rates, and — as those modules arrive — invoices, ledger entries,
                    mortgages and karigar movements). Such records are corrected with reversals and are <b>never deleted</b>, so the business cannot be removed.
                    Deactivating it blocks sign-in and keeps every record.
                </p>
                <button class="px-4 py-2 rounded-lg text-white text-sm font-semibold" :class="shop.status === 'active' ? 'bg-rose-600' : 'bg-emerald-600'" @click="toggleStatus">
                    {{ shop.status === 'active' ? 'Deactivate business' : 'Activate business' }}
                </button>
            </template>

            <template v-else-if="shop.branches?.length">
                <p class="text-sm text-rose-700 mb-3">This business still has branches. Delete or deactivate the branches first; a business with branches cannot be deleted.</p>
                <button class="px-4 py-2 rounded-lg text-white text-sm font-semibold" :class="shop.status === 'active' ? 'bg-rose-600' : 'bg-emerald-600'" @click="toggleStatus">
                    {{ shop.status === 'active' ? 'Deactivate business' : 'Activate business' }}
                </button>
            </template>

            <template v-else-if="isSuperAdmin">
                <p class="text-sm text-rose-700 mb-3">
                    Nothing has ever been recorded against this business, so it can still be removed — for a mistaken sign-up or a test business. Deleting it also
                    removes its sign-in accounts and settings, and cannot be undone.
                </p>
                <button v-if="!dangerOpen" class="px-4 py-2 rounded-lg bg-rose-600 text-white text-sm font-semibold" @click="dangerOpen = true">Delete this business…</button>
                <form v-else class="flex flex-wrap items-end gap-2" @submit.prevent="destroyShop">
                    <div>
                        <label class="text-xs font-medium text-rose-700 block mb-1" for="confirm-name">Type the exact name to confirm: <b>{{ shop.name }}</b></label>
                        <input id="confirm-name" v-model="deleteForm.confirm_name" class="rounded-lg border-rose-300 text-sm" style="min-width:260px" autocomplete="off">
                        <div v-if="deleteForm.errors.confirm_name" class="text-rose-600 text-xs mt-1" role="alert">{{ deleteForm.errors.confirm_name }}</div>
                    </div>
                    <button class="px-4 py-2 rounded-lg bg-rose-600 text-white text-sm font-semibold disabled:opacity-60" :disabled="deleteForm.processing">
                        {{ deleteForm.processing ? 'Deleting…' : 'Confirm delete' }}
                    </button>
                    <button type="button" class="px-4 py-2 rounded-lg border text-sm" @click="dangerOpen = false; deleteForm.reset()">Cancel</button>
                </form>
            </template>

            <template v-else>
                <p class="text-sm text-rose-700 mb-3">Only a super administrator can delete a business. You can deactivate it instead.</p>
                <button class="px-4 py-2 rounded-lg text-white text-sm font-semibold" :class="shop.status === 'active' ? 'bg-rose-600' : 'bg-emerald-600'" @click="toggleStatus">
                    {{ shop.status === 'active' ? 'Deactivate business' : 'Activate business' }}
                </button>
            </template>
        </div>
    </AdminLayout>
</template>
