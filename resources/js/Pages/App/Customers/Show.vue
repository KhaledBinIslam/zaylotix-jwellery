<script setup>
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import PartyForm from '@/Components/parties/PartyForm.vue';
import { useFlashToast } from '@/Components/parties/useFlashToast';
import { useI18n } from '@/composables/useI18n';
import { formatMoney, formatPlain } from '@/support/format';
import { telHref } from '@/support/parties';

/** One customer's profile: contact, address, special days, identity, notes. No balances — those come from the ledger. */
const props = defineProps({ party: Object, can: Object, duplicates: { type: Object, default: null } });
const { t, lang } = useI18n();
useFlashToast();
const num = (v) => formatPlain(v, { lang: lang.value });
const open = ref(false);
const dash = (v) => v || '—';
</script>

<template>
    <Head :title="party.name" />
    <AppLayout :title="t('customers.title')">
        <div class="zj-pagehead">
            <div style="min-width:0">
                <Link :href="route('app.customers.index')" class="zj-muted">‹ {{ t('customers.back') }}</Link>
                <h1 style="overflow-wrap:anywhere">{{ party.name }}</h1>
                <p v-if="party.name_en">{{ party.name_en }}</p>
                <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px">
                    <span v-if="party.is_customer" class="zj-badge is-good">{{ t('parties.role.customer') }}</span>
                    <span v-if="party.is_supplier" class="zj-badge is-info">{{ t('parties.role.supplier') }}</span>
                    <span v-if="party.is_karigar" class="zj-badge is-warn">{{ t('parties.role.karigar') }}</span>
                    <span class="zj-badge" :class="party.is_active ? 'is-good' : ''">{{ party.is_active ? t('parties.status.active') : t('parties.status.inactive') }}</span>
                </div>
            </div>
            <div v-if="can.manage" class="zj-actions">
                <button type="button" class="zj-btn zj-btn--primary" @click="open = true">{{ t('common.edit') }}</button>
            </div>
        </div>

        <div class="zj-grid cols-2">
            <div class="zj-card">
                <div class="zj-card-h">{{ t('parties.show.contact') }}</div>
                <dl class="ps-list">
                    <dt>{{ t('parties.phone') }}</dt><dd class="zj-num"><a v-if="telHref(party.phone)" :href="telHref(party.phone)">{{ num(party.phone) }}</a><template v-else>—</template></dd>
                    <dt>{{ t('parties.phone2') }}</dt><dd class="zj-num"><a v-if="telHref(party.phone2)" :href="telHref(party.phone2)">{{ num(party.phone2) }}</a><template v-else>—</template></dd>
                    <dt>{{ t('parties.email') }}</dt><dd>{{ dash(party.email) }}</dd>
                </dl>
            </div>
            <div class="zj-card">
                <div class="zj-card-h">{{ t('parties.show.address') }}</div>
                <dl class="ps-list">
                    <dt>{{ t('parties.address') }}</dt><dd>{{ dash(party.address) }}</dd>
                    <dt>{{ t('parties.area') }}</dt><dd>{{ dash(party.area) }}</dd>
                </dl>
            </div>
            <div class="zj-card">
                <div class="zj-card-h">{{ t('parties.show.days') }}</div>
                <dl class="ps-list">
                    <dt>{{ t('parties.birthday') }}</dt><dd class="zj-num">{{ party.birthday ? num(party.birthday) : '—' }}</dd>
                    <dt>{{ t('parties.anniversary') }}</dt><dd class="zj-num">{{ party.anniversary ? num(party.anniversary) : '—' }}</dd>
                </dl>
            </div>
            <div class="zj-card">
                <div class="zj-card-h">{{ t('parties.show.identity') }}</div>
                <dl class="ps-list">
                    <dt>{{ t('parties.nid') }}</dt><dd class="zj-num">{{ party.nid ? num(party.nid) : '—' }}</dd>
                    <dt>{{ t('parties.creditLimit') }}</dt><dd class="zj-num">{{ party.credit_limit ? formatMoney(party.credit_limit, { lang }) : '—' }}</dd>
                </dl>
            </div>
        </div>

        <div class="zj-card" style="margin-top:14px">
            <div class="zj-card-h">{{ t('parties.show.notes') }}</div>
            <div class="zj-card-b" style="white-space:pre-line;overflow-wrap:anywhere">{{ party.notes || t('parties.notProvided') }}</div>
        </div>

        <Sheet v-if="can.manage" v-model="open" :title="t('customers.edit')" wide>
            <PartyForm role="customer" :party="party" :duplicates="duplicates" @saved="open = false" @cancel="open = false" />
        </Sheet>
    </AppLayout>
</template>

<style scoped>
.ps-list { margin: 0; padding: 14px 18px; display: grid; grid-template-columns: minmax(90px, 140px) minmax(0, 1fr); gap: 8px 12px; }
.ps-list dt { color: var(--mut); font-size: 12.5px; font-weight: 700; }
.ps-list dd { margin: 0; overflow-wrap: anywhere; }
</style>
