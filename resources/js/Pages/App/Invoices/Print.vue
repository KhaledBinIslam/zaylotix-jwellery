<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { translations } from '@/i18n';
import { formatGrams, formatMoney, formatPlain, toBnDigits } from '@/support/format';

/**
 * The printable invoice, built ONLY from the stored snapshot (never live item/rate data). Language = the shop's language
 * (not the viewer's). Shop name, address, TIN/BIN/trade licence are printed exactly as stored in settings — nothing here
 * validates their format. Three layouts: A4, 80 mm and 58 mm thermal rolls (CSS only; printed with the browser's print
 * dialog). Not tested on any particular printer.
 */
const props = defineProps({ invoice: Object, paper: String, printLang: String, shopInfo: Object });
const L = computed(() => (props.printLang === 'en' ? 'en' : 'bn'));
function t(key, vars) {
    const e = translations[key];
    let s = e ? (e[L.value] ?? e.bn) : key;
    for (const [k, v] of Object.entries(vars || {})) s = s.replaceAll(`{${k}}`, v);
    return s;
}
const money = (v) => formatMoney(v, { scale: 2, lang: L.value });
const plain = (v) => formatPlain(v, { lang: L.value });
const grams = (w) => formatGrams(w.grams, { lang: L.value });
const words = (w) => (L.value === 'bn' ? toBnDigits(w.text_bn) : w.text_en);
const nonZero = (v) => /[1-9]/.test(String(v ?? ''));
const thermal = computed(() => props.paper !== 'a4');
const shopName = computed(() => (L.value === 'en' && props.shopInfo.name_en ? props.shopInfo.name_en : props.shopInfo.name));
function printNow() { if (typeof window !== 'undefined') window.print(); }
</script>

<template>
    <Head :title="invoice.number" />
    <div :class="['inv-print', `paper-${paper}`]">
        <div class="no-print inv-bar">
            <Link :href="route('app.invoices.show', invoice.id)">{{ t('print.back') }}</Link>
            <a :href="route('app.invoices.print', { invoice: invoice.id, paper: 'a4' })">A4</a>
            <a :href="route('app.invoices.print', { invoice: invoice.id, paper: '80' })">80mm</a>
            <a :href="route('app.invoices.print', { invoice: invoice.id, paper: '58' })">58mm</a>
            <button type="button" @click="printNow">{{ t('print.now') }}</button>
            <small>{{ t('invoices.printNote') }}</small>
        </div>

        <header class="inv-head">
            <h1>{{ shopName }}</h1>
            <p v-if="shopInfo.address">{{ shopInfo.address }}</p>
            <p v-if="shopInfo.phone">{{ t('print.phone') }}: {{ plain(shopInfo.phone) }}</p>
            <p v-if="shopInfo.tin_no || shopInfo.bin_no || shopInfo.trade_license_no" class="inv-ids">
                <span v-if="shopInfo.tin_no">{{ t('print.tin') }}: {{ shopInfo.tin_no }}</span>
                <span v-if="shopInfo.bin_no">{{ t('print.bin') }}: {{ shopInfo.bin_no }}</span>
                <span v-if="shopInfo.trade_license_no">{{ t('print.tradeLicense') }}: {{ shopInfo.trade_license_no }}</span>
            </p>
            <h2>{{ invoice.status === 'cancelled' ? t('print.cancelled') : t('print.invoice') }}</h2>
            <p><b>{{ invoice.number }}</b> · {{ plain(invoice.issue_date) }}</p>
            <p>{{ t('print.customer') }}: {{ invoice.party ? invoice.party.name : t('invoices.walkIn') }}<template v-if="invoice.party?.phone"> · {{ plain(invoice.party.phone) }}</template></p>
        </header>

        <table v-if="!thermal && invoice.lines.length" class="inv-lines">
            <thead><tr><th>{{ t('sales.item') }}</th><th>{{ t('sales.purity') }}</th><th>{{ t('sales.gross') }}</th><th>{{ t('sales.net') }}</th><th class="r">{{ t('pos.rate') }}</th><th class="r">{{ t('sales.goldValue') }}</th><th class="r">{{ t('sales.wastage') }}</th><th class="r">{{ t('sales.making') }}</th><th class="r">{{ t('sales.stone') }}</th><th class="r">{{ t('sales.discount') }}</th><th class="r">{{ t('sales.tax') }}</th><th class="r">{{ t('sales.lineTotal') }}</th></tr></thead>
            <tbody>
                <tr v-for="l in invoice.lines" :key="l.id">
                    <td>{{ l.tag_no }} {{ l.name }}</td><td>{{ l.purity_code }}</td>
                    <td>{{ grams(l.gross) }}<br><small>{{ words(l.gross) }}</small></td>
                    <td>{{ grams(l.net) }}<br><small>{{ words(l.net) }}</small></td>
                    <td class="r">{{ money(l.rate_per_bhori) }}</td><td class="r">{{ money(l.gold_value) }}</td><td class="r">{{ money(l.wastage_amount) }}</td>
                    <td class="r">{{ money(l.making_charge) }}</td><td class="r">{{ money(l.stone_charge) }}</td><td class="r">{{ money(l.line_discount) }}</td>
                    <td class="r">{{ money(l.tax) }}</td><td class="r"><b>{{ money(l.line_total) }}</b></td>
                </tr>
            </tbody>
        </table>
        <div v-else-if="thermal" class="inv-roll">
            <div v-for="l in invoice.lines" :key="l.id" class="inv-roll-line">
                <div><b>{{ l.tag_no }}</b> {{ l.name }} · {{ l.purity_code }}</div>
                <div>{{ t('sales.net') }}: {{ grams(l.net) }} ({{ words(l.net) }})</div>
                <div>{{ t('invoices.perBhori', { rate: money(l.rate_per_bhori) }) }}</div>
                <div class="row"><span>{{ t('sales.goldValue') }}</span><span>{{ money(l.gold_value) }}</span></div>
                <div v-if="nonZero(l.wastage_amount)" class="row"><span>{{ t('sales.wastage') }}</span><span>{{ money(l.wastage_amount) }}</span></div>
                <div v-if="nonZero(l.making_charge)" class="row"><span>{{ t('sales.making') }}</span><span>{{ money(l.making_charge) }}</span></div>
                <div v-if="nonZero(l.stone_charge)" class="row"><span>{{ t('sales.stone') }}</span><span>{{ money(l.stone_charge) }}</span></div>
                <div v-if="nonZero(l.line_discount)" class="row"><span>{{ t('sales.discount') }}</span><span>−{{ money(l.line_discount) }}</span></div>
                <div v-if="nonZero(l.tax)" class="row"><span>{{ t('sales.tax') }}</span><span>{{ money(l.tax) }}</span></div>
                <div class="row"><b>{{ t('sales.lineTotal') }}</b><b>{{ money(l.line_total) }}</b></div>
            </div>
        </div>

        <section v-if="invoice.ornament_lines?.length" class="inv-og">
            <h3>{{ t('orn.inv.section') }}</h3>
            <table v-if="!thermal" class="inv-lines">
                <thead><tr><th>{{ t('sales.item') }}</th><th class="r">{{ t('orn.inv.qty') }}</th><th class="r">{{ t('orn.inv.unit') }}</th><th class="r">{{ t('sales.subtotal') }}</th><th class="r">{{ t('sales.discount') }}</th><th class="r">{{ t('sales.tax') }}</th><th class="r">{{ t('sales.lineTotal') }}</th></tr></thead>
                <tbody>
                    <tr v-for="o in invoice.ornament_lines" :key="`o${o.id}`">
                        <td>{{ o.code }} {{ o.name }}</td><td class="r">{{ plain(String(o.quantity)) }}</td><td class="r">{{ money(o.unit_price) }}</td>
                        <td class="r">{{ money(o.subtotal) }}</td><td class="r">{{ money(o.line_discount) }}</td><td class="r">{{ money(o.tax) }}</td><td class="r"><b>{{ money(o.line_total) }}</b></td>
                    </tr>
                </tbody>
            </table>
            <div v-else class="inv-roll">
                <div v-for="o in invoice.ornament_lines" :key="`o${o.id}`" class="inv-roll-line">
                    <div><b>{{ o.code }}</b> {{ o.name }}</div>
                    <div class="row"><span>{{ plain(String(o.quantity)) }} × {{ money(o.unit_price) }}</span><span>{{ money(o.subtotal) }}</span></div>
                    <div v-if="nonZero(o.line_discount)" class="row"><span>{{ t('sales.discount') }}</span><span>−{{ money(o.line_discount) }}</span></div>
                    <div v-if="nonZero(o.tax)" class="row"><span>{{ t('sales.tax') }}</span><span>{{ money(o.tax) }}</span></div>
                    <div class="row"><b>{{ t('sales.lineTotal') }}</b><b>{{ money(o.line_total) }}</b></div>
                </div>
            </div>
        </section>

        <section v-if="invoice.old_gold" class="inv-og">
            <h3>{{ t('invoices.oldGold') }} · {{ t('invoices.oldGoldNo', { number: invoice.old_gold.number }) }}</h3>
            <table v-if="!thermal" class="inv-lines">
                <thead><tr><th>{{ t('sales.purity') }}</th><th>{{ t('sales.gross') }}</th><th>{{ t('sales.net') }}</th><th>{{ t('sales.fine') }}</th><th class="r">{{ t('pos.rate') }}</th><th class="r">{{ t('oldgold.grossValue') }}</th><th class="r">{{ t('oldgold.deduction') }}</th><th class="r">{{ t('oldgold.value') }}</th></tr></thead>
                <tbody>
                    <tr v-for="l in invoice.old_gold.lines" :key="l.id">
                        <td>{{ l.purity_code }}<template v-if="l.description"><br><small>{{ l.description }}</small></template></td>
                        <td>{{ grams(l.gross) }}<br><small>{{ words(l.gross) }}</small></td>
                        <td>{{ grams(l.net) }}<br><small>{{ words(l.net) }}</small></td>
                        <td>{{ grams(l.fine) }}</td>
                        <td class="r">{{ money(l.rate_per_bhori) }}</td><td class="r">{{ money(l.gross_value) }}</td>
                        <td class="r">−{{ money(l.deduction_amount) }}<br><small>{{ t('invoices.deductionPct', { pct: plain(l.deduction_percent) }) }}</small></td>
                        <td class="r"><b>{{ money(l.value) }}</b></td>
                    </tr>
                </tbody>
            </table>
            <div v-else class="inv-roll">
                <div v-for="l in invoice.old_gold.lines" :key="l.id" class="inv-roll-line">
                    <div><b>{{ l.purity_code }}</b><template v-if="l.description"> · {{ l.description }}</template></div>
                    <div>{{ t('sales.gross') }}: {{ grams(l.gross) }} · {{ t('sales.net') }}: {{ grams(l.net) }}</div>
                    <div>{{ t('sales.fine') }}: {{ grams(l.fine) }}</div>
                    <div>{{ t('invoices.perBhori', { rate: money(l.rate_per_bhori) }) }}</div>
                    <div class="row"><span>{{ t('oldgold.grossValue') }}</span><span>{{ money(l.gross_value) }}</span></div>
                    <div class="row"><span>{{ t('invoices.deductionPct', { pct: plain(l.deduction_percent) }) }}</span><span>−{{ money(l.deduction_amount) }}</span></div>
                    <div class="row"><b>{{ t('oldgold.value') }}</b><b>{{ money(l.value) }}</b></div>
                </div>
            </div>
            <div class="row"><b>{{ t('invoices.oldGoldValue') }}</b><b>{{ money(invoice.old_gold.total_value) }}</b></div>
        </section>

        <table class="inv-totals">
            <tbody>
                <tr><td>{{ t('sales.subtotal') }}</td><td class="r">{{ money(invoice.subtotal) }}</td></tr>
                <tr v-if="nonZero(invoice.discount_total)"><td>{{ t('sales.discount') }}</td><td class="r">−{{ money(invoice.discount_total) }}</td></tr>
                <tr v-if="nonZero(invoice.tax_total)"><td>{{ t('sales.tax') }}</td><td class="r">{{ money(invoice.tax_total) }}</td></tr>
                <tr v-if="nonZero(invoice.round_off)"><td>{{ t('sales.roundOff') }}</td><td class="r">{{ money(invoice.round_off) }}</td></tr>
                <tr><th>{{ t('sales.grandTotal') }}</th><th class="r">{{ money(invoice.grand_total) }}</th></tr>
                <tr v-for="p in invoice.payments" :key="p.id"><td>{{ t(`pos.method.${p.method}`) }}</td><td class="r">{{ money(p.amount) }}</td></tr>
                <template v-if="invoice.old_gold">
                    <tr><td>{{ t('invoices.oldGoldPaid') }}</td><td class="r">{{ money(invoice.old_gold.total_value) }}</td></tr>
                    <tr><td>{{ t('invoices.moneyPaid') }}</td><td class="r">{{ money(invoice.money_paid_total) }}</td></tr>
                    <tr><td>{{ t('sales.paid') }}</td><td class="r">{{ money(invoice.paid_total) }}</td></tr>
                </template>
                <tr><th>{{ t('sales.due') }}</th><th class="r">{{ money(invoice.due_total) }}</th></tr>
            </tbody>
        </table>

        <footer class="inv-foot">
            <p v-if="shopInfo.receipt_footer">{{ shopInfo.receipt_footer }}</p>
            <p>{{ t('print.thanks') }}</p>
            <p v-if="!thermal" class="inv-sign">{{ t('print.signature') }}</p>
        </footer>
    </div>
</template>

<style scoped>
.inv-print { background: #fff; color: #000; font-size: 13px; margin: 0 auto; padding: 12px; }
.paper-a4 { max-width: 190mm; }
.paper-80 { max-width: 72mm; font-size: 12px; }
.paper-58 { max-width: 48mm; font-size: 10.5px; }
.inv-head { text-align: center; margin-bottom: 8px; }
.inv-head h1 { font-size: 1.5em; margin: 0; }
.inv-head h2 { font-size: 1.1em; margin: 6px 0 2px; }
.inv-head p { margin: 1px 0; }
.inv-ids span + span::before { content: ' · '; }
table { width: 100%; border-collapse: collapse; }
.inv-lines th, .inv-lines td { border: 1px solid #000; padding: 3px 4px; vertical-align: top; }
.inv-og { margin-top: 8px; }
.inv-og h3 { font-size: 1em; margin: 4px 0; }
.inv-totals { margin-top: 8px; }
.inv-totals td, .inv-totals th { padding: 2px 4px; text-align: left; }
.r { text-align: right !important; }
.inv-roll-line { border-bottom: 1px dashed #000; padding: 4px 0; }
.row { display: flex; justify-content: space-between; gap: 6px; }
.inv-foot { text-align: center; margin-top: 10px; }
.inv-sign { text-align: right; margin-top: 40px; border-top: 1px solid #000; display: inline-block; float: right; padding-top: 2px; }
.inv-bar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; margin-bottom: 10px; }
@media print {
    .no-print { display: none !important; }
    .inv-print { padding: 0; max-width: none; }
}
</style>
