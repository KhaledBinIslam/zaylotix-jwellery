<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';

const props = defineProps({ shops: { type: Array, default: () => [] } });

const accountTypeLabel = { demo: 'Demo', trial: 'Trial', paid: 'Paid', internal: 'Internal' };
const accountTypeBadge = { demo: 'bg-amber-100 text-amber-700', trial: 'bg-sky-100 text-sky-700', paid: 'bg-emerald-100 text-emerald-700', internal: 'bg-gray-200 text-gray-700' };

// the default view is the paying businesses; "all" is one tap away
const accountTypeFilter = ref('paid');
const filteredShops = computed(() => (accountTypeFilter.value === 'all' ? props.shops : props.shops.filter((s) => s.account_type === accountTypeFilter.value)));

// The recurring-revenue figure counts paid, active, MAIN businesses only. A branch bills on its own subscription
// row unless it follows its parent, so each paid branch with its own fee is counted too — what is excluded is
// anything not paid. (The same rule the dashboard uses: Shop::paidAccounts().)
const paidActive = computed(() => props.shops.filter((s) => s.is_active && s.account_type === 'paid'));
const monthlyRevenue = computed(() => {
    // fees arrive as numbers from the server; sum in whole paisa to avoid float drift, then format
    const paisa = paidActive.value.reduce((sum, s) => sum + Math.round(Number(s.monthly_fee || 0) * 100), 0);
    return (paisa / 100).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
});

function toggle(shop) {
    const deactivating = shop.status === 'active';
    if (!confirm(`${deactivating ? 'Deactivate' : 'Activate'} "${shop.name}"?${deactivating ? ' The owner and staff will be signed out and unable to sign in again.' : ''}`)) return;
    router.post(route('admin.shops.toggleStatus', shop.id), {}, { preserveScroll: true });
}

function impersonate(shop) {
    if (!confirm(`Sign in as "${shop.name}"'s owner? This is written to the audit log.`)) return;
    router.post(route('admin.impersonate.start', shop.id));
}
</script>

<template>
    <Head title="Businesses" />
    <AdminLayout active="shops">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
            <div>
                <h1 class="text-2xl font-bold">Businesses</h1>
                <p class="text-sm text-gray-500 mt-1">
                    Monthly subscription revenue: <span class="font-semibold text-emerald-700">৳{{ monthlyRevenue }}</span>
                    across {{ paidActive.length }} paid, active {{ paidActive.length === 1 ? 'business' : 'businesses' }}
                </p>
            </div>
            <div class="flex items-center gap-3">
                <label class="sr-only" for="account-type-filter">Account type</label>
                <select id="account-type-filter" v-model="accountTypeFilter" class="border rounded-lg px-3 py-2 text-sm">
                    <option value="all">All account types</option>
                    <option value="paid">Paid</option>
                    <option value="trial">Trial</option>
                    <option value="demo">Demo</option>
                    <option value="internal">Internal</option>
                </select>
                <Link :href="route('admin.shops.create')" class="px-4 py-2 rounded-lg bg-brand-purple text-white font-semibold text-sm">+ New business</Link>
            </div>
        </div>

        <div class="bg-white border rounded-xl overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="bg-gray-50 text-gray-500 text-xs uppercase">
                    <tr>
                        <th class="text-left px-4 py-3">Business</th>
                        <th class="text-left px-4 py-3">Account</th>
                        <th class="text-left px-4 py-3">Plan</th>
                        <th class="text-left px-4 py-3">Fee (৳/mo)</th>
                        <th class="text-left px-4 py-3">Users</th>
                        <th class="text-left px-4 py-3">Expiry</th>
                        <th class="text-left px-4 py-3">Status</th>
                        <th class="text-right px-4 py-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="s in filteredShops" :key="s.id" class="border-t hover:bg-gray-50">
                        <td class="px-4 py-3">
                            <Link :href="route('admin.shops.show', s.id)" class="font-medium text-gray-900 hover:text-brand-purple-700 hover:underline">{{ s.name }}</Link>
                            <span class="ml-1.5 text-xs font-mono text-gray-400" title="Business ID">#{{ s.id }}</span>
                            <span v-if="s.parent_shop_id" class="ml-1.5 px-1.5 py-0.5 rounded text-[10px] font-semibold bg-sky-100 text-sky-700" :title="`Branch of #${s.parent_shop_id}`">Branch</span>
                            <div class="text-xs text-gray-500">{{ s.phone }}</div>
                        </td>
                        <td class="px-4 py-3">
                            <span class="px-2 py-1 rounded-full text-xs font-semibold" :class="accountTypeBadge[s.account_type]">{{ accountTypeLabel[s.account_type] }}</span>
                        </td>
                        <td class="px-4 py-3 capitalize">{{ s.plan }}</td>
                        <td class="px-4 py-3">{{ s.monthly_fee ? '৳' + Number(s.monthly_fee).toLocaleString('en-IN') : '—' }}</td>
                        <td class="px-4 py-3">{{ s.users_count }}</td>
                        <td class="px-4 py-3">
                            {{ s.subscription_expiry || '—' }}
                            <span v-if="s.days_left !== null" class="block text-xs" :class="s.days_left < 3 ? 'text-rose-600' : 'text-gray-400'">{{ s.days_left }} days left</span>
                        </td>
                        <td class="px-4 py-3">
                            <span class="px-2 py-1 rounded-full text-xs font-semibold" :class="s.is_active ? 'bg-emerald-100 text-emerald-700' : 'bg-rose-100 text-rose-700'">
                                {{ s.is_active ? 'Active' : 'Inactive' }}
                            </span>
                        </td>
                        <td class="px-4 py-3 text-right space-x-2 whitespace-nowrap">
                            <button class="inline-block text-xs font-semibold px-2.5 py-1 rounded-md bg-brand-purple-50 text-brand-purple-700" title="Sign in as this business's owner for support" @click="impersonate(s)">🕵 View as</button>
                            <Link :href="route('admin.shops.show', s.id)" class="inline-block text-xs font-semibold px-2.5 py-1 rounded-md bg-sky-50 text-sky-700">Details</Link>
                            <Link :href="route('admin.shops.edit', s.id)" class="text-xs font-semibold text-gray-600">Edit</Link>
                            <button class="text-xs font-semibold" :class="s.status === 'active' ? 'text-rose-600' : 'text-emerald-600'" @click="toggle(s)">
                                {{ s.status === 'active' ? 'Deactivate' : 'Activate' }}
                            </button>
                        </td>
                    </tr>
                    <tr v-if="!filteredShops.length">
                        <td colspan="8" class="px-4 py-10 text-center text-gray-400">No businesses match this filter.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </AdminLayout>
</template>
