<script setup>
import { Head } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import WeightInput from '@/Components/ui/WeightInput.vue';
import { useI18n } from '@/composables/useI18n';
import { cleanNumberInput, formatGrams, formatPlain } from '@/support/format';

/**
 * Karat converter. The browser only collects the weight and the two karats; the amount to add is worked out on the
 * server with exact decimals (App\Support\Gold\KaratConverter).
 */
defineProps({ karats: { type: Array, default: () => ['24', '22', '21', '18'] } });
const { t, lang } = useI18n();

const blankWeight = () => ({ mode: 'traditional', gram: '', bhori: '', ana: '', ratti: '', point: '' });
const form = reactive({ weight: blankWeight(), from: '21', to: '22', add: '' });
const result = ref(null);
const error = ref('');
const busy = ref(false);

const karat = (k) => `${formatPlain(k, { lang: lang.value })}K`;
const text = (w) => formatPlain(lang.value === 'en' ? w.text_en : w.text_bn, { lang: lang.value });
const grams = (w) => formatGrams(w.grams, { lang: lang.value });

const headline = computed(() => {
    const r = result.value;
    if (!r) return '';
    if (r.mode === 'add_alloy') return t('conv.needAlloy');
    const k = formatPlain(r.add_karat, { lang: lang.value });
    return r.add_karat === '24' ? t('conv.needPure', { karat: k }) : t('conv.needGold', { karat: k });
});

function typed(field, event) {
    form[field] = cleanNumberInput(event.target.value);
    event.target.value = form[field];
    result.value = null;
}

function pick(field, value) {
    form[field] = value;
    result.value = null;
}

async function calculate() {
    error.value = '';
    busy.value = true;
    try {
        const { data } = await window.axios.post(route('app.converter.calculate'), {
            weight: form.weight, from: form.from, to: form.to, add: form.add || null,
        });
        result.value = data;
    } catch (e) {
        result.value = null;
        const errors = e.response?.data?.errors;
        error.value = (errors && Object.values(errors)[0]?.[0]) || e.response?.data?.message || t('conv.error');
    } finally {
        busy.value = false;
    }
}

function reset() {
    Object.assign(form, { weight: blankWeight(), from: '21', to: '22', add: '' });
    result.value = null;
    error.value = '';
}
</script>

<template>
    <Head :title="t('conv.title')" />
    <AppLayout :title="t('conv.title')">
        <div class="zj-pagehead">
            <div>
                <h1>{{ t('conv.title') }}</h1>
                <p>{{ t('conv.subtitle') }}</p>
            </div>
        </div>

        <form class="zj-card zj-card-b" style="margin-bottom:16px" @submit.prevent="calculate">
            <WeightInput v-model="form.weight" :label="t('conv.weight')" />

            <div class="zj-field">
                <label for="conv-from">{{ t('conv.from') }}</label>
                <div class="zj-seg" role="group" :aria-label="t('conv.from')" style="margin-bottom:8px">
                    <button v-for="k in karats" :key="k" type="button" :class="{ 'is-on': form.from === k }" @click="pick('from', k)">{{ karat(k) }}</button>
                </div>
                <input id="conv-from" :value="form.from" inputmode="decimal" autocomplete="off" @input="typed('from', $event)">
            </div>

            <div class="zj-field">
                <label for="conv-to">{{ t('conv.to') }}</label>
                <div class="zj-seg" role="group" :aria-label="t('conv.to')" style="margin-bottom:8px">
                    <button v-for="k in karats" :key="k" type="button" :class="{ 'is-on': form.to === k }" @click="pick('to', k)">{{ karat(k) }}</button>
                </div>
                <input id="conv-to" :value="form.to" inputmode="decimal" autocomplete="off" @input="typed('to', $event)">
            </div>

            <div class="zj-field">
                <label for="conv-add">{{ t('conv.addKarat') }}</label>
                <input id="conv-add" :value="form.add" inputmode="decimal" autocomplete="off" @input="typed('add', $event)">
                <div class="zj-hint">{{ t('conv.addKaratHint') }}</div>
            </div>

            <div v-if="error" class="zj-alert" role="alert" style="margin-bottom:10px">{{ error }}</div>

            <div style="display:flex;gap:8px">
                <button type="submit" class="zj-btn zj-btn--primary" style="flex:1" :disabled="busy">{{ t('conv.calculate') }}</button>
                <button type="button" class="zj-btn" @click="reset">{{ t('conv.reset') }}</button>
            </div>
        </form>

        <div v-if="result" class="zj-card" aria-live="polite">
            <div class="zj-card-h">{{ t('conv.result') }}</div>
            <div class="zj-card-b">
                <div v-if="result.mode === 'same'" class="zj-alert">{{ t('conv.same') }}</div>

                <div v-else-if="result.mode === 'refine'" class="zj-stat">
                    <div class="zj-stat-l">{{ t('conv.refineTitle') }}</div>
                    <div class="zj-stat-s">{{ t('conv.refineBody') }}</div>
                    <div class="zj-stat-v">{{ text(result.fine) }}</div>
                    <div class="zj-stat-s">{{ t('conv.points', { points: formatPlain(result.fine.points, { lang }) }) }} · {{ grams(result.fine) }}</div>
                    <div class="zj-stat-s">{{ t('conv.refineRemove') }}: <b>{{ text(result.remove) }}</b> ({{ grams(result.remove) }})</div>
                </div>

                <div v-else class="zj-stat is-accent">
                    <div class="zj-stat-l">{{ headline }}</div>
                    <div class="zj-stat-v">{{ text(result.add) }}</div>
                    <div class="zj-stat-s">{{ t('conv.points', { points: formatPlain(result.add.points, { lang }) }) }} · {{ grams(result.add) }}</div>
                </div>

                <dl class="conv-rows">
                    <div><dt>{{ t('conv.currentWeight') }}</dt><dd>{{ text(result.weight) }} ({{ grams(result.weight) }})</dd></div>
                    <div><dt>{{ t('conv.from') }}</dt><dd>{{ karat(result.from) }}</dd></div>
                    <div><dt>{{ t('conv.to') }}</dt><dd>{{ karat(result.to) }}</dd></div>
                    <div><dt>{{ t('conv.fine') }}</dt><dd>{{ text(result.fine) }} ({{ grams(result.fine) }})</dd></div>
                    <div><dt>{{ t('conv.alloy') }}</dt><dd>{{ text(result.alloy) }} ({{ grams(result.alloy) }})</dd></div>
                    <template v-if="result.mode === 'add_gold' || result.mode === 'add_alloy'">
                        <div><dt>{{ t('conv.total') }}</dt><dd>{{ text(result.total) }} ({{ grams(result.total) }})</dd></div>
                        <div><dt>{{ t('conv.final') }}</dt><dd>{{ karat(result.final_karat) }}</dd></div>
                    </template>
                </dl>
                <p class="zj-muted" style="font-size:12.5px;margin:10px 0 0">{{ t('conv.note') }}</p>
            </div>
        </div>
    </AppLayout>
</template>

<style scoped>
.conv-rows { margin: 14px 0 0; }
.conv-rows > div { display: flex; justify-content: space-between; gap: 12px; padding: 8px 0; border-bottom: 1px solid var(--line); }
.conv-rows dt { color: var(--mut); }
.conv-rows dd { margin: 0; text-align: right; font-weight: 700; }
</style>
