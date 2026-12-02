<script setup>
import { Head } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, formatPlain } from '@/support/format';
import { translations } from '@/i18n';

/** Printable old-gold voucher from the stored snapshot, in the SHOP's language. Paper sizes are CSS only; no printer has been tested. */
const props = defineProps({ transaction: Object, paper: String, printLang: String, shopInfo: Object });
useI18n();
const L = computed(() => (props.printLang === 'en' ? 'en' : 'bn'));
const tr = (k) => translations[k]?.[L.value] || translations[k]?.bn || k;
const money = (v) => formatMoney(v, { scale: 2, lang: L.value });
const plain = (v) => formatPlain(v, { lang: L.value });
const grams = (w) => `${plain(w.grams)} ${tr('calc.gram')}`;
</script>

<template>
    <Head :title="tr('oldgold.voucher') + ' ' + transaction.number" />
    <div :class="['og-print', `paper-${paper}`]">
        <header>
            <h1>{{ L === 'en' ? (shopInfo.name_en || shopInfo.name) : shopInfo.name }}</h1>
            <p v-if="shopInfo.address">{{ shopInfo.address }}</p>
            <p v-if="shopInfo.phone" class="zj-num">{{ shopInfo.phone }}</p>
            <h2>{{ transaction.type === 'exchange' ? tr('oldgold.voucherExchange') : tr('oldgold.voucher') }}</h2>
            <p><b class="zj-num">{{ transaction.number }}</b> · {{ plain(transaction.date) }}<template v-if="transaction.status === 'cancelled'"> · {{ tr('oldgold.status.cancelled') }}</template></p>
            <p v-if="transaction.party">{{ tr('oldgold.customer') }}: {{ transaction.party.name }} <span class="zj-num">{{ transaction.party.phone }}</span></p>
            <p v-if="transaction.invoice">{{ tr('oldgold.invoice') }}: <span class="zj-num">{{ transaction.invoice.number }}</span></p>
        </header>
        <table>
            <thead><tr><th>{{ tr('oldgold.purity') }}</th><th>{{ tr('oldgold.net') }}</th><th>{{ tr('oldgold.fine') }}</th><th class="r">{{ tr('oldgold.rate') }}</th><th class="r">{{ tr('oldgold.value') }}</th></tr></thead>
            <tbody>
                <tr v-for="l in transaction.lines" :key="l.id">
                    <td>{{ l.purity_code }}<span v-if="l.description"> {{ l.description }}</span></td>
                    <td>{{ grams(l.net) }}</td>
                    <td>{{ grams(l.fine) }}</td>
                    <td class="r">{{ money(l.rate_per_bhori) }}</td>
                    <td class="r">{{ money(l.value) }}<br><small>{{ tr('oldgold.deduction') }} {{ plain(l.deduction_percent) }}% −{{ money(l.deduction_amount) }}</small></td>
                </tr>
            </tbody>
        </table>
        <p class="r"><b>{{ tr('oldgold.totalValue') }}: {{ money(transaction.total_value) }}</b></p>
        <p v-for="p in transaction.payments" :key="p.id" class="r">{{ tr(`oldgold.method.${p.method}`) }}: {{ money(p.amount) }}</p>
        <footer><span>{{ tr('oldgold.signCustomer') }}</span><span>{{ tr('oldgold.signShop') }}</span></footer>
    </div>
</template>

<style scoped>
.og-print { max-width: 190mm; margin: 0 auto; padding: 8mm; color: #000; background: #fff; font-size: 13px; }
.og-print.paper-80 { max-width: 76mm; padding: 2mm; font-size: 11px; }
.og-print.paper-58 { max-width: 54mm; padding: 1mm; font-size: 10px; }
.og-print h1 { font-size: 1.4em; margin: 0; }
.og-print h2 { font-size: 1.1em; margin: 6px 0; }
.og-print table { width: 100%; border-collapse: collapse; margin: 8px 0; }
.og-print th, .og-print td { border-bottom: 1px solid #999; padding: 3px; text-align: left; vertical-align: top; }
.og-print .r { text-align: right; }
.og-print footer { display: flex; justify-content: space-between; margin-top: 40px; border-top: 0; }
</style>
