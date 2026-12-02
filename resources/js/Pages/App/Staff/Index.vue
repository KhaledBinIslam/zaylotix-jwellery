<script setup>
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import Sheet from '@/Components/Sheet.vue';
import { useI18n } from '@/composables/useI18n';
import { confirmAsync } from '@/composables/useConfirm';

const props = defineProps({
    staff: Array,
    permissionCatalog: Object,
    rolePresets: Object,
    staffCount: Number,
    staffLimit: Number,
});

const { t, lang } = useI18n();

const open = ref(false);
const editing = ref(null); // the staff row being edited, or null when creating
const showPassword = ref(false);

const form = useForm({ name: '', phone: '', password: '', position: 'custom', permissions: [], is_active: true });

const label = (o) => (lang.value === 'en' ? o.label_en : o.label_bn);
const limitReached = computed(() => props.staffCount >= props.staffLimit);

// permissions grouped by category, in catalogue order
const groups = computed(() => {
    const map = {};
    for (const [key, def] of Object.entries(props.permissionCatalog)) {
        (map[def.category] ??= []).push({ key, label: label(def), sensitive: !!def.sensitive });
    }
    return Object.entries(map).map(([cat, items]) => ({ cat, items }));
});

function startCreate() {
    editing.value = null;
    form.reset();
    form.clearErrors();
    form.position = 'cashier';
    applyPreset();
    open.value = true;
}
function startEdit(s) {
    editing.value = s;
    form.clearErrors();
    form.name = s.name;
    form.phone = s.phone;
    form.password = '';
    form.position = s.position || 'custom';
    form.permissions = [...(s.permissions || [])];
    form.is_active = !!s.is_active;
    open.value = true;
}
function applyPreset() {
    const preset = props.rolePresets[form.position];
    if (preset) form.permissions = [...preset.permissions];
}
function toggleGroup(items, on) {
    const keys = items.map((i) => i.key);
    form.permissions = on
        ? [...new Set([...form.permissions, ...keys])]
        : form.permissions.filter((k) => !keys.includes(k));
    form.position = 'custom';
}
function tickedAll(items) { return items.every((i) => form.permissions.includes(i.key)); }
function onTick() { form.position = 'custom'; } // hand-editing makes it a custom role

function submit() {
    const done = { preserveScroll: true, onSuccess: () => { open.value = false; } };
    if (editing.value) form.put(route('app.staff.update', editing.value.id), done);
    else form.post(route('app.staff.store'), done);
}
async function deactivate(s) {
    if (!(await confirmAsync(t('staff.deactivateConfirm', { name: s.name })))) return;
    router.delete(route('app.staff.destroy', s.id), { preserveScroll: true });
}
function reactivate(s) {
    router.put(route('app.staff.update', s.id), { name: s.name, phone: s.phone, is_active: true }, { preserveScroll: true });
}
const positionLabel = (p) => (props.rolePresets[p] ? label(props.rolePresets[p]) : t('staff.custom'));
</script>

<template>
    <Head :title="t('staff.title')" />
    <AppLayout :title="t('staff.title')">
        <div class="zj-pagehead">
            <div>
                <h1>{{ t('staff.title') }}</h1>
                <p>{{ t('staff.subtitle') }}</p>
            </div>
            <div class="zj-actions">
                <span class="zj-badge" :class="limitReached ? 'is-warn' : ''">{{ t('staff.count', { count: staffCount, limit: staffLimit }) }}</span>
                <button type="button" class="zj-btn zj-btn--primary" :disabled="limitReached" @click="startCreate">{{ t('staff.add') }}</button>
            </div>
        </div>

        <div v-if="limitReached" class="zj-alert is-warn" style="margin-bottom:14px">{{ t('staff.limitReached') }}</div>
        <div class="zj-alert" style="margin-bottom:14px">{{ t('staff.ownerNote') }}</div>

        <div class="zj-card">
            <div class="zj-tablewrap">
                <table class="zj-table">
                    <thead><tr><th>{{ t('staff.name') }}</th><th>{{ t('staff.phone') }}</th><th>{{ t('staff.role') }}</th><th>{{ t('staff.permissions') }}</th><th>{{ t('common.status') }}</th><th /></tr></thead>
                    <tbody>
                        <tr v-for="s in staff" :key="s.id" :style="{ opacity: s.is_active ? 1 : .6 }">
                            <td><b>{{ s.name }}</b></td>
                            <td class="zj-num">{{ s.phone }}</td>
                            <td>{{ positionLabel(s.position) }}</td>
                            <td>{{ t('staff.permCount', { n: (s.permissions || []).length }) }}</td>
                            <td><span class="zj-badge" :class="s.is_active ? 'is-good' : ''">{{ s.is_active ? t('staff.statusActive') : t('staff.statusInactive') }}</span></td>
                            <td style="text-align:right;white-space:nowrap">
                                <button type="button" class="zj-btn zj-btn--sm" @click="startEdit(s)">{{ t('common.edit') }}</button>
                                <button v-if="s.is_active" type="button" class="zj-btn zj-btn--sm zj-btn--danger" @click="deactivate(s)">{{ t('staff.deactivate') }}</button>
                                <button v-else type="button" class="zj-btn zj-btn--sm" :disabled="limitReached" @click="reactivate(s)">{{ t('staff.activate') }}</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-if="!staff.length" class="zj-empty"><b>{{ t('staff.none') }}</b></div>
        </div>

        <Sheet v-model="open" :title="editing ? t('staff.edit') : t('staff.add')" wide>
            <form @submit.prevent="submit">
                <div class="zj-row">
                    <div class="zj-field"><label>{{ t('staff.name') }}</label><input v-model="form.name" required><div v-if="form.errors.name" class="zj-err">{{ form.errors.name }}</div></div>
                    <div class="zj-field"><label>{{ t('staff.phone') }}</label><input v-model="form.phone" inputmode="tel" required><div v-if="form.errors.phone" class="zj-err">{{ form.errors.phone }}</div></div>
                </div>
                <div class="zj-field">
                    <label>{{ editing ? t('staff.passwordNew') : t('staff.password') }}</label>
                    <div style="display:flex;gap:8px">
                        <input v-model="form.password" :type="showPassword ? 'text' : 'password'" autocomplete="new-password" :required="!editing">
                        <button type="button" class="zj-btn" @click="showPassword = !showPassword">{{ showPassword ? t('login.hidePassword') : t('login.showPassword') }}</button>
                    </div>
                    <div class="zj-hint">{{ t('staff.passwordHint') }}</div>
                    <div v-if="form.errors.password" class="zj-err">{{ form.errors.password }}</div>
                </div>
                <div class="zj-field">
                    <label>{{ t('staff.preset') }}</label>
                    <select v-model="form.position" @change="applyPreset">
                        <option v-for="(p, key) in rolePresets" :key="key" :value="key">{{ label(p) }}</option>
                        <option value="custom">{{ t('staff.custom') }}</option>
                    </select>
                    <div class="zj-hint">{{ t('staff.presetHelp') }}</div>
                </div>

                <div class="zj-alert is-warn" style="margin-bottom:12px">{{ t('staff.sensitiveHelp') }}</div>
                <div v-for="g in groups" :key="g.cat" class="zj-card" style="margin-bottom:10px">
                    <div class="zj-card-h" style="padding:10px 14px">
                        {{ t(`perm.cat.${g.cat}`) }}
                        <span style="margin-left:auto;display:flex;gap:6px">
                            <button type="button" class="zj-btn zj-btn--sm" :disabled="tickedAll(g.items)" @click="toggleGroup(g.items, true)">{{ t('staff.selectAll') }}</button>
                            <button type="button" class="zj-btn zj-btn--sm" @click="toggleGroup(g.items, false)">{{ t('staff.clear') }}</button>
                        </span>
                    </div>
                    <div class="zj-card-b" style="padding:10px 14px">
                        <label v-for="i in g.items" :key="i.key" style="display:flex;align-items:center;gap:10px;padding:5px 0;font-size:14px">
                            <input v-model="form.permissions" type="checkbox" :value="i.key" @change="onTick">
                            <span>{{ i.label }}</span>
                            <span v-if="i.sensitive" class="zj-badge is-warn">{{ t('staff.sensitive') }}</span>
                        </label>
                    </div>
                </div>
                <div v-if="form.errors.permissions" class="zj-err" style="margin-bottom:10px">{{ form.errors.permissions }}</div>

                <button type="submit" class="zj-btn zj-btn--primary zj-btn--block" :disabled="form.processing">{{ form.processing ? t('common.saving') : t('common.save') }}</button>
            </form>
        </Sheet>
    </AppLayout>
</template>
