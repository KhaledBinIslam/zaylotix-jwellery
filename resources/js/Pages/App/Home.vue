<script setup>
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLayout from '@/Layouts/AppLayout.vue';
import { useI18n } from '@/composables/useI18n';
import { useNav } from '@/composables/useNav';
import { ICONS } from '@/support/navIcons';
import { formatMoney, formatPlain } from '@/support/format';

/**
 * Owner's landing page. Every figure here comes from the server's `widgets` — each module contributes its own
 * (today's rates, sales, dues, mortgages …) only once it exists and only from real records. Nothing on this page
 * is a placeholder number: a module that has not been built simply has no tile.
 */
const props = defineProps({
    subscription: { type: Object, default: () => ({}) },
    widgets: { type: Array, default: () => [] },
});

const { t, lang } = useI18n();
const page = usePage();
const { groups } = useNav();

// A widget carries its figure as an exact decimal STRING plus how to show it; nothing is computed here.
//   label | label_bn + label_en   the tile title      value + format('money'|text)   the figure
//   sub (string | {key, params})   the small line       trend {direction, percent}     optional ▲/▼ with a percent
const widgetLabel = (w) => w.label ?? (lang.value === 'en' ? w.label_en : w.label_bn);
// a whole-taka rate shows without ".00"; anything with real paisa keeps both decimals (formatMoney truncates, never rounds)
const widgetValue = (w) => (w.format === 'money'
    ? formatMoney(w.value, { lang: lang.value, scale: /^-?\d+(\.0+)?$/.test(String(w.value)) ? 0 : 2 })
    : w.value);
const widgetSub = (w) => (w.sub && typeof w.sub === 'object' ? t(w.sub.key, w.sub.params || {}) : w.sub);
const trendArrow = (d) => ({ up: '▲', down: '▼' }[d] || '■');
const trendLabel = (d) => t(`home.rate.${d}`);

const firstName = computed(() => (page.props.auth?.user?.name || '').split(' ')[0]);
// shortcuts: every visible menu entry except Home itself
const shortcuts = computed(() => groups.value.flatMap((g) => g.items).filter((i) => i.key !== 'home').slice(0, 8));
const icon = (k) => ICONS[k] || ICONS.box;
</script>

<template>
    <Head :title="t('nav.home')" />
    <AppLayout :title="t('nav.home')">
        <div class="zj-pagehead">
            <div>
                <h1>{{ t('home.greeting', { name: firstName }) }}</h1>
                <p>{{ page.props.shop?.name }}</p>
            </div>
        </div>

        <!-- module widgets -->
        <div v-if="widgets.length" class="zj-grid cols-4" style="margin-bottom:18px">
            <div v-for="w in widgets" :key="w.key" class="zj-card zj-stat" :class="{ 'is-accent': w.tone === 'accent', 'is-good': w.tone === 'good' }">
                <div class="zj-stat-l">{{ widgetLabel(w) }}</div>
                <div class="zj-stat-v">{{ widgetValue(w) }}</div>
                <div v-if="w.sub" class="zj-stat-s">{{ widgetSub(w) }}</div>
                <div v-if="w.trend" class="zj-stat-s" :title="trendLabel(w.trend.direction)">
                    <span aria-hidden="true">{{ trendArrow(w.trend.direction) }}</span>
                    {{ trendLabel(w.trend.direction) }}<template v-if="w.trend.direction !== 'flat'">{{ ' ' + formatPlain(w.trend.percent.replace('-', ''), { lang }) }}%</template>
                </div>
            </div>
        </div>

        <div v-if="subscription.days_left !== null && subscription.days_left !== undefined" class="zj-card zj-card-b" style="margin-bottom:18px">
            <b>{{ t('home.subscription') }}</b>
            <span class="zj-muted"> — {{ t('shell.subscriptionDays', { days: subscription.days_left }) }}</span>
            <span v-if="subscription.expiry" class="zj-muted"> ({{ subscription.expiry }})</span>
        </div>

        <div v-if="shortcuts.length" class="zj-card">
            <div class="zj-card-h">{{ t('home.shortcuts') }}</div>
            <div class="zj-card-b zj-grid cols-4">
                <Link v-for="s in shortcuts" :key="s.key" :href="s.href" class="zj-btn" style="justify-content:flex-start">
                    <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon(s.icon)" />
                    {{ t(s.label) }}
                </Link>
            </div>
        </div>

        <div v-if="!widgets.length" class="zj-alert" style="margin-top:18px">
            <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon('help')" />
            <div>{{ t('home.noDataYet') }}</div>
        </div>
    </AppLayout>
</template>
