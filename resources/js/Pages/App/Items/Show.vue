<script setup>
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import PhotoCard from '@/Components/ui/PhotoCard.vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import AdjustmentForm from '@/Components/inventory/AdjustmentForm.vue';
import TransferForm from '@/Components/inventory/TransferForm.vue';
import WriteOffForm from '@/Components/inventory/WriteOffForm.vue';
import MovementList from '@/Components/inventory/MovementList.vue';
import EstimatePanel from '@/Components/inventory/EstimatePanel.vue';
import ItemStatusBadge from '@/Components/inventory/ItemStatusBadge.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { formatMoney, formatPlain } from '@/support/format';

/**
 * One piece: details, its stock ledger (append-only), a pending weight correction (maker–checker), transfer, write-off and
 * the price ESTIMATE. Stock is changed only as the branch that holds the piece (`here`); an owner looking at another branch
 * reads it and is told to switch branch.
 */
const props = defineProps({
    item: Object, movements: Array, adjustment: Object, transfer: Object, estimate: Object, categories: Array, purities: Array,
    targets: Array, here: Boolean, actingShopId: Number, userId: Number, can: Object,
});
const { t, lang } = useI18n();
useFlashToast();

const sheet = ref(null); // 'adjust' | 'transfer' | 'writeoff' | 'edit'
const close = () => { sheet.value = null; };
const money = (v) => formatMoney(v, { scale: 2, lang: lang.value });
const catName = computed(() => (props.item.category ? (lang.value === 'en' ? props.item.category.name_en : props.item.category.name_bn) : '—'));
const purityName = computed(() => (props.item.purity ? (lang.value === 'en' ? props.item.purity.label_en : props.item.purity.label_bn) : '—'));
const plain = (v) => formatPlain(v, { lang: lang.value });

const writable = computed(() => props.here && props.item.status === 'in_stock');
const canAdjust = computed(() => props.can.adjust && props.here && ['in_stock', 'reserved'].includes(props.item.status) && !props.adjustment);

const edit = useForm({ name_bn: props.item.name_bn ?? '', name_en: props.item.name_en ?? '', design_no: props.item.design_no ?? '', barcode: props.item.barcode, notes: props.item.notes ?? '' });
function saveEdit() { edit.patch(route('app.items.update', props.item.id), { preserveScroll: true, onSuccess: close }); }

const note = ref('');
function decide(kind) {
    router.post(route(`app.items.adjustments.${kind}`, [props.item.id, props.adjustment.id]), { note: note.value }, { preserveScroll: true, onSuccess: () => { note.value = ''; } });
}
const transferCancel = () => router.post(route('app.transfers.cancel', props.transfer.id), {}, { preserveScroll: true });
</script>

<template>
    <Head :title="t('items.title') + ' ' + item.tag_no" />
    <AppLayout :title="t('items.title')">
        <div class="zj-pagehead">
            <div>
                <h1><span class="zj-num">{{ item.tag_no }}</span> <ItemStatusBadge :status="item.status" /></h1>
                <p>{{ catName }}<span v-if="item.name_bn || item.name_en"> · {{ lang === 'en' ? item.name_en || item.name_bn : item.name_bn || item.name_en }}</span></p>
            </div>
            <div class="zj-actions">
                <Link :href="route('app.items.index')" class="zj-btn">{{ t('common.back') }}</Link>
                <template v-if="here">
                    <button v-if="can.manage && ['in_stock', 'reserved'].includes(item.status)" type="button" class="zj-btn" @click="sheet = 'edit'">{{ t('common.edit') }}</button>
                    <button v-if="canAdjust" type="button" class="zj-btn" @click="sheet = 'adjust'">{{ t('items.adjust.open') }}</button>
                    <button v-if="can.transfer && writable && !adjustment" type="button" class="zj-btn" @click="sheet = 'transfer'">{{ t('items.transfer.open') }}</button>
                    <button v-if="can.manage && writable && !adjustment" type="button" class="zj-btn zj-btn--danger" @click="sheet = 'writeoff'">{{ t('items.writeoff.open') }}</button>
                </template>
            </div>
        </div>

        <PhotoCard :photo="item.photo" :alt="item.tag_no" :action="route('app.items.photo.store', item.id)" :remove="route('app.items.photo.destroy', item.id)" :can-edit="can.manage" />

        <div v-if="!here" class="zj-alert is-warn" style="margin-bottom:14px">{{ t('items.otherBranch', { branch: item.branch?.name }) }}</div>

        <!-- a weight correction waiting for a decision -->
        <div v-if="adjustment" class="zj-card" style="margin-bottom:14px;border-color:var(--orange)">
            <div class="zj-card-h">{{ t('items.adjust.pending') }} <span class="zj-badge is-warn">{{ t('rates.status.pending') }}</span></div>
            <div class="zj-card-b">
                <div class="zj-grid cols-3">
                    <div><div class="zj-muted">{{ t('items.gross') }}</div><WeightText :weight="item.gross" compact /> → <WeightText :weight="adjustment.proposed.gross" compact /></div>
                    <div><div class="zj-muted">{{ t('calc.stoneWeight') }}</div><WeightText :weight="item.stone" compact /> → <WeightText :weight="adjustment.proposed.stone" compact /></div>
                    <div v-if="adjustment.proposed.purity"><div class="zj-muted">{{ t('calc.purity') }}</div>{{ item.purity?.code }} → <b>{{ adjustment.proposed.purity.code }}</b></div>
                </div>
                <div v-if="adjustment.proposed.cost_changes" class="zj-hint" style="margin-top:6px">{{ t('items.adjust.costChanges') }}<span v-if="adjustment.proposed.cost_price !== null"> → {{ money(adjustment.proposed.cost_price) }}</span></div>
                <p style="margin:10px 0 0">{{ adjustment.reason }}</p>
                <div class="zj-hint">{{ t('rates.by') }}: {{ adjustment.requested_by }} · {{ adjustment.at }}</div>

                <div v-if="adjustment.can_reject" style="margin-top:12px">
                    <div class="zj-field"><input v-model="note" :placeholder="t('items.adjust.decisionNote')" maxlength="500"></div>
                    <button v-if="adjustment.can_decide" type="button" class="zj-btn zj-btn--primary" @click="decide('approve')">{{ t('rates.approve') }}</button>
                    <button type="button" class="zj-btn" @click="decide('reject')">{{ adjustment.self ? t('items.adjust.withdraw') : t('rates.reject') }}</button>
                    <div v-if="adjustment.self && !adjustment.can_decide" class="zj-hint" style="margin-top:6px">{{ t('items.adjust.ownRequest') }}</div>
                </div>
            </div>
        </div>

        <div v-if="transfer" class="zj-alert is-warn" style="margin-bottom:14px">
            <div style="flex:1">{{ t('items.transfer.pending', { from: transfer.from, to: transfer.to }) }}<span v-if="transfer.note"> — {{ transfer.note }}</span></div>
            <button v-if="can.transfer && here" type="button" class="zj-btn zj-btn--sm" @click="transferCancel">{{ t('items.transfer.cancel') }}</button>
        </div>

        <div class="zj-grid" style="grid-template-columns:minmax(0,1.2fr) minmax(0,1fr);align-items:start">
            <div>
                <div class="zj-card" style="margin-bottom:14px">
                    <div class="zj-card-h">{{ t('items.details') }}</div>
                    <div class="zj-card-b">
                        <table class="zj-table"><tbody>
                            <tr><td class="zj-muted">{{ t('items.barcode') }}</td><td class="zj-num">{{ item.barcode }}</td></tr>
                            <tr><td class="zj-muted">{{ t('calc.purity') }}</td><td>{{ purityName }} ({{ item.purity?.code }})</td></tr>
                            <tr><td class="zj-muted">{{ t('items.gross') }}</td><td><WeightText :weight="item.gross" /></td></tr>
                            <tr><td class="zj-muted">{{ t('calc.stoneWeight') }}</td><td><WeightText :weight="item.stone" /></td></tr>
                            <tr><td class="zj-muted">{{ t('items.net') }}</td><td><WeightText :weight="item.net" /></td></tr>
                            <tr><td class="zj-muted">{{ t('items.fine') }}</td><td><WeightText :weight="item.fine" /><div class="zj-hint">{{ t('items.fineSnapshot') }}</div></td></tr>
                            <tr v-if="item.making.type !== 'none'"><td class="zj-muted">{{ t('calc.making') }}</td><td>{{ t('calc.making.' + item.making.type) }}: {{ plain(item.making.value) }}</td></tr>
                            <tr v-if="item.wastage.type !== 'none'"><td class="zj-muted">{{ t('calc.wastage') }}</td><td>{{ t('calc.wastage.' + item.wastage.type) }}: {{ plain(item.wastage.value) }}</td></tr>
                            <tr v-if="item.stone_charge !== '0.00'"><td class="zj-muted">{{ t('calc.stoneCharge') }}</td><td>{{ money(item.stone_charge) }}</td></tr>
                            <tr v-if="item.design_no"><td class="zj-muted">{{ t('items.designNo') }}</td><td>{{ item.design_no }}</td></tr>
                            <tr v-if="item.cost_price !== undefined && item.cost_price !== null"><td class="zj-muted">{{ t('items.cost') }}</td><td>{{ money(item.cost_price) }}</td></tr>
                            <tr><td class="zj-muted">{{ t('shell.branch') }}</td><td>{{ item.branch?.name }}</td></tr>
                            <tr><td class="zj-muted">{{ t('items.createdBy') }}</td><td>{{ item.created_by }} · {{ item.created_at }}</td></tr>
                            <tr v-if="item.notes"><td class="zj-muted">{{ t('common.note') }}</td><td>{{ item.notes }}</td></tr>
                        </tbody></table>
                    </div>
                </div>
            </div>
            <EstimatePanel :estimate="estimate" :show-weights="false" />
        </div>

        <div class="zj-card" style="margin-top:14px">
            <div class="zj-card-h">{{ t('items.history') }}</div>
            <MovementList :movements="movements" />
        </div>

        <Sheet :model-value="sheet === 'adjust'" :title="t('items.adjust.open')" wide @update:model-value="close"><AdjustmentForm :item="item" :purities="purities" :can-see-cost="can.seeCost" @done="close" /></Sheet>
        <Sheet :model-value="sheet === 'transfer'" :title="t('items.transfer.open')" @update:model-value="close"><TransferForm :item="item" :targets="targets" @done="close" /></Sheet>
        <Sheet :model-value="sheet === 'writeoff'" :title="t('items.writeoff.open')" @update:model-value="close"><WriteOffForm :item="item" @done="close" /></Sheet>
        <Sheet :model-value="sheet === 'edit'" :title="t('common.edit')" @update:model-value="close">
            <form @submit.prevent="saveEdit">
                <div class="zj-field"><label>{{ t('items.nameBn') }}</label><input v-model="edit.name_bn" maxlength="255"></div>
                <div class="zj-field"><label>{{ t('items.nameEn') }}</label><input v-model="edit.name_en" maxlength="255"></div>
                <div class="zj-field"><label>{{ t('items.designNo') }}</label><input v-model="edit.design_no" maxlength="60"></div>
                <div class="zj-field"><label>{{ t('items.barcode') }}</label><input v-model="edit.barcode" maxlength="64"><div v-if="edit.errors.barcode" class="zj-err">{{ edit.errors.barcode }}</div></div>
                <div class="zj-field"><label>{{ t('common.note') }}</label><textarea v-model="edit.notes" rows="3" maxlength="2000" /></div>
                <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" :disabled="edit.processing">{{ t('common.save') }}</button>
            </form>
        </Sheet>
    </AppLayout>
</template>

<style scoped>
@media (max-width: 1023px) {
    .zj-grid { grid-template-columns: minmax(0, 1fr) !important; }
}
</style>
