<script setup>
import { Head, Link, router } from '@inertiajs/vue3';
import { reactive } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightText from '@/Components/inventory/WeightText.vue';
import { useI18n } from '@/composables/useI18n';
import { useFlashToast } from '@/composables/useFlashToast';
import { confirmAsync } from '@/composables/useConfirm';
import { toBnDigits } from '@/support/format';

/**
 * Branch transfers, from the point of view of the branch you are acting as. INCOMING waits for you to accept or reject;
 * OUTGOING can be cancelled by the sender. An owner switches branch (top bar) to act for the other side.
 */
defineProps({ incoming: Array, outgoing: Array, recent: Array, branch: Object });
const { t, lang } = useI18n();
useFlashToast();

const notes = reactive({});
const post = (name, id, body = {}) => router.post(route(name, id), body, { preserveScroll: true });
async function accept(tr) { if (await confirmAsync(t('transfers.acceptConfirm', { tag: tr.item.tag_no }))) post('app.transfers.accept', tr.id); }
async function reject(tr) { if (await confirmAsync(t('transfers.rejectConfirm', { tag: tr.item.tag_no }))) post('app.transfers.reject', tr.id, { note: notes[tr.id] || '' }); }
async function cancel(tr) { if (await confirmAsync(t('transfers.cancelConfirm', { tag: tr.item.tag_no }))) post('app.transfers.cancel', tr.id); }
const catName = (c) => (c ? (lang.value === 'en' ? c.name_en : c.name_bn) : '');
const when = (s) => (s ? (lang.value === 'bn' ? toBnDigits(s) : s) : '');
</script>

<template>
    <Head :title="t('transfers.title')" />
    <AppLayout :title="t('transfers.title')">
        <div class="zj-pagehead">
            <div><h1>{{ t('transfers.title') }}</h1><p>{{ t('transfers.subtitle', { branch: branch.name }) }}</p></div>
        </div>

        <template v-for="block in [{ key: 'incoming', rows: incoming }, { key: 'outgoing', rows: outgoing }]" :key="block.key">
            <div class="zj-card" style="margin-bottom:16px">
                <div class="zj-card-h">{{ t('transfers.' + block.key) }} <span class="zj-badge" :class="block.rows.length ? 'is-warn' : ''">{{ block.rows.length }}</span></div>
                <div v-if="!block.rows.length" class="zj-empty">{{ t('transfers.none') }}</div>
                <div v-for="tr in block.rows" :key="tr.id" class="zj-card-b" style="border-top:1px solid var(--line)">
                    <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                        <Link :href="route('app.items.show', tr.item.id)"><b class="zj-num">{{ tr.item.tag_no }}</b></Link>
                        <span class="zj-badge">{{ tr.item.purity }}</span>
                        <span>{{ catName(tr.item.category) }}</span>
                        <span style="margin-left:auto" class="zj-muted">{{ tr.from }} → {{ tr.to }}</span>
                    </div>
                    <div style="display:flex;gap:18px;margin:6px 0;font-size:13px">
                        <span><span class="zj-muted">{{ t('items.net') }}</span> <WeightText :weight="tr.item.net" compact /></span>
                        <span><span class="zj-muted">{{ t('items.fine') }}</span> <WeightText :weight="tr.item.fine" compact /></span>
                    </div>
                    <div class="zj-hint">{{ t('rates.by') }}: {{ tr.requested_by }} · {{ when(tr.created_at) }}<span v-if="tr.note"> — {{ tr.note }}</span></div>
                    <div style="margin-top:10px;display:flex;flex-wrap:wrap;gap:8px;align-items:center">
                        <template v-if="block.key === 'incoming'">
                            <input v-model="notes[tr.id]" :placeholder="t('transfers.rejectNote')" maxlength="500" style="max-width:240px">
                            <button type="button" class="zj-btn zj-btn--primary zj-btn--sm" @click="accept(tr)">{{ t('rates.approve') }}</button>
                            <button type="button" class="zj-btn zj-btn--sm" @click="reject(tr)">{{ t('rates.reject') }}</button>
                        </template>
                        <button v-else type="button" class="zj-btn zj-btn--sm" @click="cancel(tr)">{{ t('items.transfer.cancel') }}</button>
                    </div>
                </div>
            </div>
        </template>

        <div v-if="recent.length" class="zj-card">
            <div class="zj-card-h">{{ t('transfers.recent') }}</div>
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <tbody>
                        <tr v-for="tr in recent" :key="tr.id">
                            <td><Link :href="route('app.items.show', tr.item.id)"><b class="zj-num">{{ tr.item.tag_no }}</b></Link></td>
                            <td>{{ tr.from }} → {{ tr.to }}</td>
                            <td><span class="zj-badge" :class="tr.status === 'accepted' ? 'is-good' : tr.status === 'rejected' ? 'is-bad' : ''">{{ t('transfers.status.' + tr.status) }}</span></td>
                            <td class="zj-muted">{{ tr.decided_by }} · {{ when(tr.decided_at) }}<span v-if="tr.decision_note"> — {{ tr.decision_note }}</span></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </AppLayout>
</template>
