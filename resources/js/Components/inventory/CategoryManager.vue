<script setup>
import { router, useForm } from '@inertiajs/vue3';
import { useI18n } from '@/composables/useI18n';

defineProps({ categories: { type: Array, required: true } });
const { t, lang } = useI18n();
const form = useForm({ code: '', name_bn: '', name_en: '', metal: 'gold' });
function add() { form.post(route('app.itemCategories.store'), { preserveScroll: true, onSuccess: () => form.reset() }); }
function toggle(c) { router.patch(route('app.itemCategories.update', c.id), { is_active: !c.is_active }, { preserveScroll: true }); }
</script>

<template>
    <div>
        <div class="zj-tablewrap">
            <table class="zj-table">
                <tbody>
                    <tr v-for="c in categories" :key="c.id" :style="{ opacity: c.is_active ? 1 : .55 }">
                        <td><b>{{ lang === 'en' ? c.name_en : c.name_bn }}</b> <span class="zj-badge">{{ c.code }}</span> <span class="zj-badge">{{ t('items.metal.' + c.metal) }}</span></td>
                        <td style="text-align:right"><button type="button" class="zj-btn zj-btn--sm" @click="toggle(c)">{{ c.is_active ? t('purity.deactivate') : t('purity.activate') }}</button></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <form style="margin-top:14px" @submit.prevent="add">
            <div class="zj-row">
                <div class="zj-field"><label>{{ t('purity.code') }}</label><input v-model="form.code" maxlength="32" placeholder="toe-ring" required><div v-if="form.errors.code" class="zj-err">{{ form.errors.code }}</div></div>
                <div class="zj-field"><label>{{ t('purity.metal') }}</label><select v-model="form.metal"><option v-for="m in ['gold', 'silver', 'other']" :key="m" :value="m">{{ t('items.metal.' + m) }}</option></select></div>
            </div>
            <div class="zj-row">
                <div class="zj-field"><label>{{ t('purity.labelBn') }}</label><input v-model="form.name_bn" required></div>
                <div class="zj-field"><label>{{ t('purity.labelEn') }}</label><input v-model="form.name_en" required></div>
            </div>
            <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" :disabled="form.processing">{{ t('items.categoryAdd') }}</button>
        </form>
    </div>
</template>
