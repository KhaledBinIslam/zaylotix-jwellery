<script setup>
import { Head, router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import axios from 'axios';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, toBnDigits } from '@/support/format';

/**
 * Subscription renewal (owner only, SubscriptionRenewalController). Pays Zaylotix's own merchant account for one more
 * month at the shop's monthly fee. Only providers the platform admin has configured AND enabled are offered; the
 * gateway credentials never reach the browser (only the provider keys do). Initiate -> the server returns the
 * gateway's hosted-payment URL -> full-page navigation there. The gateway sends the browser back to this page with
 * ?gateway_reference=..., and the page polls the status route until the payment settles (the IPN and the browser
 * return can arrive in either order). The live bKash/Nagad/SSLCommerz flows have NOT been tested here.
 */
const props = defineProps({
    subscription: { type: Object, required: true },
    providers: { type: Array, default: () => [] },
    payments: { type: Array, default: () => [] },
    returned: { type: Object, default: null },
});
const { t, lang } = useI18n();

const money = (v) => formatMoney(v, { lang: lang.value });
const num = (v) => (lang.value === 'bn' ? toBnDigits(String(v)) : String(v));
const providerName = (p) => t(`billing.provider.${p}`);
const statusName = (s) => t(`billing.status.${s}`) === `billing.status.${s}` ? s : t(`billing.status.${s}`);

const daysText = computed(() => {
    const d = props.subscription.days_left;
    if (d === null || d === undefined) return t('billing.noExpiry');
    if (d < 0) return t('billing.expiredAgo', { n: num(-d) });
    if (d === 0) return t('billing.expiresToday');
    return t('billing.daysLeft', { n: num(d) });
});
const canPay = computed(() => props.providers.length > 0 && Number(props.subscription.monthly_fee) > 0);

const busy = ref('');
const error = ref('');
async function pay(provider) {
    if (busy.value) return;
    busy.value = provider;
    error.value = '';
    try {
        const { data } = await axios.post(route('app.subscriptionRenewal.initiate', provider), {}, { headers: { Accept: 'application/json' } });
        if (!data?.redirect_url) throw new Error('no redirect_url');
        window.location.assign(data.redirect_url);
    } catch (e) {
        error.value = e?.response?.data?.message || t('billing.initiateFailed');
        busy.value = '';
    }
}

// ---- after returning from the gateway ----
const pollStatus = ref(props.returned?.status || null);
let timer = null;
let tries = 0;
const MAX_TRIES = 40; // ~2 minutes at 3s
const polling = computed(() => pollStatus.value === 'pending' && tries < MAX_TRIES);
async function poll() {
    tries++;
    try {
        const { data } = await axios.get(route('app.subscriptionRenewal.status', props.returned.reference), { headers: { Accept: 'application/json' } });
        pollStatus.value = data.status;
    } catch (e) {
        // a transient failure just waits for the next tick
    }
    if (pollStatus.value !== 'pending') {
        stop();
        router.reload({ only: ['subscription', 'payments'] });
    } else if (tries >= MAX_TRIES) {
        stop();
        pollStatus.value = 'timeout';
    }
}
function stop() { if (timer) { clearInterval(timer); timer = null; } }
onMounted(() => { if (props.returned && props.returned.status === 'pending') timer = setInterval(poll, 3000); });
onBeforeUnmount(stop);
</script>

<template>
    <Head :title="t('billing.title')" />
    <AppLayout :title="t('billing.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('billing.title') }}</h1><p>{{ t('billing.subtitle') }}</p></div>
        </div>
        <p class="zj-alert">{{ t('billing.untested') }}</p>

        <div v-if="returned" class="zj-card zj-card-b sr-sec" role="status" aria-live="polite">
            <p v-if="pollStatus === 'completed'"><b>{{ t('billing.return.completed') }}</b></p>
            <p v-else-if="pollStatus === 'failed'"><b>{{ t('billing.return.failed') }}</b></p>
            <p v-else-if="pollStatus === 'timeout'">{{ t('billing.return.timeout') }}</p>
            <p v-else>{{ t('billing.return.pending') }}</p>
            <p class="zj-muted">{{ t('billing.reference') }}: <span class="zj-num">{{ returned.reference }}</span></p>
        </div>

        <div class="zj-card zj-card-b sr-sec">
            <dl class="sr-grid">
                <dt>{{ t('billing.plan') }}</dt><dd>{{ subscription.plan || '—' }}</dd>
                <dt>{{ t('billing.expiry') }}</dt><dd class="zj-num">{{ subscription.expiry ? num(subscription.expiry) : '—' }}</dd>
                <dt>{{ t('billing.remaining') }}</dt><dd :class="{ 'sr-warn': subscription.days_left !== null && subscription.days_left <= 7 }">{{ daysText }}</dd>
                <dt>{{ t('billing.monthlyFee') }}</dt><dd class="zj-num">{{ money(subscription.monthly_fee) }}</dd>
            </dl>
        </div>

        <div class="zj-card zj-card-b sr-sec">
            <h2>{{ t('billing.payTitle') }}</h2>
            <p v-if="!providers.length" class="zj-muted">{{ t('billing.noProviders') }}</p>
            <p v-else-if="Number(subscription.monthly_fee) <= 0" class="zj-muted">{{ t('billing.noFee') }}</p>
            <template v-else>
                <p class="zj-muted">{{ t('billing.payHint', { amount: money(subscription.monthly_fee) }) }}</p>
                <div class="sr-row">
                    <button v-for="p in providers" :key="p" type="button" class="zj-btn zj-btn--primary" :disabled="!canPay || !!busy || polling" @click="pay(p)">
                        {{ busy === p ? t('billing.redirecting') : t('billing.payWith', { provider: providerName(p) }) }}
                    </button>
                </div>
            </template>
            <div v-if="error" class="zj-alert" role="alert">{{ error }}</div>
            <p class="zj-muted">{{ t('billing.manualHint') }}</p>
        </div>

        <div class="zj-card zj-card-b sr-sec">
            <h2>{{ t('billing.history') }}</h2>
            <p v-if="!payments.length" class="zj-muted">{{ t('billing.noHistory') }}</p>
            <div v-else class="sr-scroll"><table class="zj-table">
                <thead><tr><th>{{ t('billing.date') }}</th><th>{{ t('billing.method') }}</th><th>{{ t('billing.amount') }}</th><th>{{ t('billing.statusCol') }}</th><th>{{ t('billing.reference') }}</th></tr></thead>
                <tbody>
                    <tr v-for="row in payments" :key="row.reference">
                        <td class="zj-num">{{ num(row.created_at) }}</td>
                        <td>{{ providerName(row.provider) }}</td>
                        <td class="zj-num">{{ money(row.amount) }}</td>
                        <td>{{ statusName(row.status) }}</td>
                        <td class="zj-num">{{ row.reference }}</td>
                    </tr>
                </tbody>
            </table></div>
        </div>
    </AppLayout>
</template>

<style scoped>
.sr-sec { margin-bottom: 14px; }
.sr-sec h2 { font-size: 1rem; font-weight: 700; margin-bottom: 8px; }
.sr-grid { display: grid; grid-template-columns: max-content 1fr; gap: 6px 16px; }
.sr-grid dt { color: var(--muted, #667); }
.sr-grid dd { font-weight: 600; }
.sr-warn { color: var(--red, #c0392b); }
.sr-scroll { overflow-x: auto; }
.sr-row { display: flex; flex-wrap: wrap; gap: 8px; margin: 8px 0; }
</style>
