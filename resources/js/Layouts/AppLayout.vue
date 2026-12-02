<script setup>
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import Toast from '@/Components/Toast.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import ZaylotixMark from '@/Components/ZaylotixMark.vue';
import { useI18n } from '@/composables/useI18n';
import { useNav } from '@/composables/useNav';
import { useVersionCheck } from '@/composables/useVersionCheck';
import { resolvedTheme, toggleTheme } from '@/composables/useTheme';
import { ICONS } from '@/support/navIcons';
import { formatMoney } from '@/support/format';
import { useFlashToast } from '@/composables/useFlashToast';

/**
 * The shop-facing application shell. Bangla by default, English available.
 *
 *  - Sidebar: grouped, collapsible on desktop (state remembered per browser), off-canvas drawer on tablet/phone.
 *  - Phone: a 4-tab bottom bar for the daily essentials; everything else is in the drawer.
 *  - Header: page title, today's gold rate chip (when the rates module has data), branch switcher (owners with
 *    branches), language, theme, notifications, user menu.
 *  - Banners (never silent): support mode (a platform admin is viewing as this user), subscription expiring,
 *    a newer build is available.
 */
defineProps({ title: { type: String, default: '' } });

const page = usePage();
useFlashToast(); // show the server's success / error message after every save, on every page
const { t, lang } = useI18n();
const { groups, mobileTabs } = useNav();
// phone tab labels: the short one-word form when the catalogue has it, otherwise the normal menu label
const tabLabel = (i) => { const k = `nav.short.${i.key}`; const v = t(k); return v === k ? t(i.label) : v; };
const versionCheck = useVersionCheck();

const user = computed(() => page.props.auth?.user);
const shop = computed(() => page.props.shop);
const branches = computed(() => page.props.branches);
const notifications = computed(() => page.props.notifications);
const impersonating = computed(() => page.props.impersonating);
// today's headline rate from the rate book (server: RateSummary::chip) — { label_bn, label_en, rate, updated }; the
// rate is an exact decimal string and is only formatted here, never computed
const rateChip = computed(() => {
    const c = page.props.rateChip;
    if (!c) return null;
    return {
        label: lang.value === 'en' ? c.label_en : c.label_bn,
        rate: formatMoney(c.rate, { lang: lang.value, scale: /^\d+(\.0+)?$/.test(String(c.rate)) ? 0 : 2 }),
        updated: c.updated,
    };
});

const daysLeft = computed(() => {
    const d = shop.value?.subscription_expiry ? Math.ceil((new Date(shop.value.subscription_expiry) - new Date()) / 86400000) : null;
    return d;
});
const showExpiry = computed(() => user.value?.role === 'owner' && daysLeft.value !== null && daysLeft.value <= 7 && daysLeft.value >= 0);

// ---- sidebar state (collapsed is remembered; the drawer is transient)
const COLLAPSE_KEY = 'zj_side_collapsed';
const collapsed = ref(false);
const drawerOpen = ref(false);
const menu = ref(null); // 'user' | 'bell' | null

onMounted(() => {
    try { collapsed.value = localStorage.getItem(COLLAPSE_KEY) === '1'; } catch { /* storage blocked — default expanded */ }
    window.addEventListener('keydown', onKey);
    document.addEventListener('click', onDocClick);
});
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKey);
    document.removeEventListener('click', onDocClick);
});
const offNavigate = router.on('navigate', () => { drawerOpen.value = false; menu.value = null; });
onBeforeUnmount(() => offNavigate());

function onKey(e) { if (e.key === 'Escape') { drawerOpen.value = false; menu.value = null; } }
function onDocClick(e) { if (!e.target.closest?.('[data-zj-menu]')) menu.value = null; }
function toggleCollapse() {
    collapsed.value = !collapsed.value;
    try { localStorage.setItem(COLLAPSE_KEY, collapsed.value ? '1' : '0'); } catch { /* ignore */ }
}
function toggleMenu(name) { menu.value = menu.value === name ? null : name; }

// ---- actions
function switchLang() {
    const next = lang.value === 'bn' ? 'en' : 'bn';
    try { localStorage.setItem('zaylotix_lang', next); } catch { /* ignore */ }
    router.patch(route('app.settings.lang'), { lang: next }, { preserveScroll: true, preserveState: true });
}
const dark = ref(false);
onMounted(() => { dark.value = resolvedTheme() === 'dark'; });
function flipTheme() { toggleTheme(); dark.value = resolvedTheme() === 'dark'; }
function logout() { router.post(route('app.logout')); }
function switchBranch(e) { router.post(route('app.branches.switch', e.target.value)); }
function stopImpersonating() { router.post(route('admin.impersonate.stop')); }
function readNotification(n) { if (!n.read) router.post(route('app.notifications.read', n.id), {}, { preserveScroll: true, preserveState: true }); }
function readAll() { router.post(route('app.notifications.readAll'), {}, { preserveScroll: true, preserveState: true }); }
const reload = () => window.location.reload();
const icon = (k) => ICONS[k] || ICONS.box;
</script>

<template>
    <a class="zj-skip" href="#zj-main">{{ t('shell.skipToContent') }}</a>

    <div class="zj-shell">
        <div class="zj-scrim" :class="{ 'is-on': drawerOpen }" @click="drawerOpen = false" />

        <!-- ================= sidebar ================= -->
        <aside class="zj-side" :class="{ 'is-collapsed': collapsed, 'is-open': drawerOpen }" :aria-label="t('shell.openMenu')">
            <div class="zj-brand">
                <img v-if="shop?.logo_url" :src="shop.logo_url" alt="" width="34" height="34" style="border-radius:8px;object-fit:contain">
                <ZaylotixMark v-else :size="34" />
                <div class="zj-brand-text">
                    <div class="zj-brand-name">Zaylotix</div>
                    <div class="zj-brand-sub">Jewellery ERP</div>
                </div>
                <button type="button" class="zj-iconbtn zj-only-mobile" style="margin-left:auto" :aria-label="t('shell.closeMenu')" @click="drawerOpen = false">
                    <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon('x')" />
                </button>
            </div>

            <div v-if="shop" class="zj-shopline">
                <b>{{ shop.name }}</b>
                <span v-if="shop.area">{{ shop.area }}</span>
            </div>

            <nav class="zj-nav">
                <div v-for="g in groups" :key="g.key" class="zj-nav-group">
                    <div class="zj-nav-label">{{ t(g.label) }}</div>
                    <Link v-for="i in g.items" :key="i.key" :href="i.href" class="zj-nav-item" :class="{ 'is-on': i.on }" :title="collapsed ? t(i.label) : null" :aria-current="i.on ? 'page' : null">
                        <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon(i.icon)" />
                        <span class="zj-nav-text">{{ t(i.label) }}</span>
                    </Link>
                </div>
            </nav>

            <div class="zj-side-foot zj-hide-sm">
                <button type="button" class="zj-nav-item" style="width:100%;background:none;border:0;cursor:pointer;font:inherit" :aria-label="collapsed ? t('shell.expand') : t('shell.collapse')" @click="toggleCollapse">
                    <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon(collapsed ? 'chevronRight' : 'chevronLeft')" />
                    <span class="zj-nav-text">{{ collapsed ? t('shell.expand') : t('shell.collapse') }}</span>
                </button>
            </div>
        </aside>

        <!-- ================= main ================= -->
        <div class="zj-main">
            <header class="zj-top">
                <button type="button" class="zj-iconbtn zj-only-mobile" :aria-label="t('shell.openMenu')" @click="drawerOpen = true">
                    <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon('menu')" />
                </button>
                <div class="zj-top-title">{{ title }}</div>
                <div class="zj-top-spacer" />

                <div v-if="rateChip" class="zj-chip zj-hide-sm" :title="rateChip.updated">
                    {{ rateChip.label }} <b class="zj-num">{{ rateChip.rate }}</b>
                </div>

                <select v-if="branches" class="zj-select zj-hide-sm" :aria-label="t('shell.branch')" :value="branches.find((b) => b.active)?.id" @change="switchBranch">
                    <option v-for="b in branches" :key="b.id" :value="b.id">{{ b.name }}{{ b.area ? ' — ' + b.area : '' }}</option>
                </select>

                <button type="button" class="zj-iconbtn" :aria-label="t('shell.language')" style="font-weight:800;font-size:13px;width:auto;padding:0 10px" @click="switchLang">
                    {{ lang === 'bn' ? 'EN' : 'বাং' }}
                </button>
                <button type="button" class="zj-iconbtn zj-hide-sm" :aria-label="t('shell.theme')" @click="flipTheme">
                    <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon(dark ? 'sun' : 'moon')" />
                </button>

                <!-- notifications -->
                <div style="position:relative" data-zj-menu>
                    <button type="button" class="zj-iconbtn" :aria-label="t('shell.notifications')" :aria-expanded="menu === 'bell'" @click.stop="toggleMenu('bell')">
                        <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon('bell')" />
                        <span v-if="notifications?.unread_count" class="zj-dot">{{ notifications.unread_count }}</span>
                    </button>
                    <div v-if="menu === 'bell'" class="zj-menu" style="width:min(92vw,340px)">
                        <div class="zj-menu-head" style="display:flex;align-items:center">
                            <b>{{ t('shell.notifications') }}</b>
                            <button v-if="notifications?.unread_count" type="button" class="zj-btn zj-btn--sm" style="margin-left:auto" @click="readAll">{{ t('shell.markAllRead') }}</button>
                        </div>
                        <div v-if="!notifications?.items?.length" class="zj-empty" style="padding:20px 10px">{{ t('shell.noNotifications') }}</div>
                        <button v-for="n in notifications?.items || []" :key="n.id" type="button" class="zj-menu-item" style="display:block" @click="readNotification(n)">
                            <b :style="{ opacity: n.read ? .6 : 1 }">{{ n.title }}</b>
                            <span class="zj-muted" style="display:block;font-size:12.5px;font-weight:500">{{ n.message }}</span>
                            <span class="zj-muted" style="font-size:11.5px;font-weight:500">{{ n.created_at }}</span>
                        </button>
                    </div>
                </div>

                <!-- user -->
                <div style="position:relative" data-zj-menu>
                    <button type="button" class="zj-iconbtn" style="width:auto;padding:0 6px;gap:6px" :aria-expanded="menu === 'user'" :aria-label="user?.name" @click.stop="toggleMenu('user')">
                        <span style="width:30px;height:30px;border-radius:50%;background:var(--greenSoft);color:var(--green2);display:flex;align-items:center;justify-content:center;font-weight:800">{{ (user?.name || '?').slice(0, 1) }}</span>
                    </button>
                    <div v-if="menu === 'user'" class="zj-menu">
                        <div class="zj-menu-head"><b>{{ user?.name }}</b>{{ user?.role === 'owner' ? t('shell.owner') : user?.position }}</div>
                        <div class="zj-menu-sep" />
                        <button type="button" class="zj-menu-item" @click="logout">
                            <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon('logout')" />
                            {{ t('shell.logout') }}
                        </button>
                    </div>
                </div>
            </header>

            <!-- banners: nothing important is ever silent -->
            <div v-if="impersonating" class="zj-banner is-support" role="status">
                {{ t('shell.impersonating', { name: impersonating.adminName || '—' }) }}
                <button type="button" class="zj-btn zj-btn--sm" @click="stopImpersonating">{{ t('shell.stopImpersonating') }}</button>
            </div>
            <div v-if="shop?.is_demo" class="zj-banner is-warn" role="status" data-test="demo-banner">
                {{ lang === 'en' ? 'Demo account — sample data, not market rates' : 'ডেমো অ্যাকাউন্ট — নমুনা তথ্য, বাজারদর নয়' }}
            </div>
            <div v-if="showExpiry" class="zj-banner is-warn" role="status">
                {{ t('shell.subscriptionExpiring', { days: daysLeft }) }}
            </div>
            <div v-if="versionCheck.newVersionAvailable.value && !versionCheck.dismissed.value" class="zj-banner is-info" role="status">
                {{ t('shell.newVersion') }}
                <button type="button" class="zj-btn zj-btn--sm" @click="reload">{{ t('shell.refresh') }}</button>
            </div>

            <main id="zj-main" class="zj-content" tabindex="-1">
                <slot />
            </main>
        </div>

        <!-- phone bottom tabs -->
        <nav class="zj-bottomnav" aria-label="Primary">
            <Link v-for="i in mobileTabs" :key="i.key" :href="i.href" :class="{ 'is-on': i.on }">
                <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon(i.icon)" />
                <span class="zj-bn-label">{{ tabLabel(i) }}</span>
            </Link>
            <button type="button" @click="drawerOpen = true">
                <svg class="zj-ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" v-html="icon('menu')" />
                <span class="zj-bn-label">{{ t('shell.menuShort') }}</span>
            </button>
        </nav>
    </div>

    <Toast />
    <ConfirmDialog />
</template>
