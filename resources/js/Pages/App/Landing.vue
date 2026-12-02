<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import ZaylotixGoldMark from '@/Components/ZaylotixGoldMark.vue';
import Spinner from '@/Components/Spinner.vue';
import { useI18n } from '@/composables/useI18n';
import { translations } from '@/i18n';

// Public home page at "/" for signed-out visitors (RootController). The sign-in card posts to the same throttled
// login.store route as /login (App/Auth/Login.vue). No business data reaches this page: the props are the
// subscription-expired flash flag and the optional hero image URL (null unless public/images/landing/hero.jpg exists).
// Copy lives in lang/landing.js; anything not built yet is listed ONLY in the "not yet available" section.
defineProps({ subscriptionExpired: Boolean, heroImage: { type: String, default: null } });

const lang = ref(useI18n().lang.value === 'en' ? 'en' : 'bn');
function t(key, vars) {
    let str = translations[key]?.[lang.value] ?? translations[key]?.bn ?? key;
    for (const [k, v] of Object.entries(vars || {})) str = str.replaceAll(`{${k}}`, v);
    return str;
}
function setLang(value) {
    lang.value = value;
    try { localStorage.setItem('zaylotix_lang', value); } catch { /* private mode: still works for this visit */ }
    if (typeof document !== 'undefined') document.documentElement.lang = value;
}

// Company's public contacts (supplied by the owner).
const PHONE_DISPLAY = '01979894356';
const PHONE_TEL = 'tel:+8801979894356';
const EMAIL = 'info@zaylotix.com';
const waLink = () => `https://wa.me/8801979894356?text=${encodeURIComponent(t('landing.contact.waMessage'))}`;

const NAV = [
    ['top', 'landing.nav.home'], ['features', 'landing.nav.features'], ['gold-rate', 'landing.nav.goldRate'],
    ['solutions', 'landing.nav.solutions'], ['reports', 'landing.nav.reports'], ['contact', 'landing.nav.contact'],
];

const menuOpen = ref(false);
const menuButton = ref(null);
function closeMenu() { menuOpen.value = false; }
function onKey(e) {
    if (e.key === 'Escape' && menuOpen.value) { menuOpen.value = false; menuButton.value?.focus(); }
}
onMounted(() => window.addEventListener('keydown', onKey));
onBeforeUnmount(() => window.removeEventListener('keydown', onKey));

const showPassword = ref(false);
const form = useForm({ login: '', password: '', remember: true });
function submit() {
    form.post(route('login.store'), { onFinish: () => form.reset('password') });
}

const loginInput = ref(null);
function goToSignIn() {
    menuOpen.value = false;
    const card = document.getElementById('signin');
    const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    card?.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
    loginInput.value?.focus({ preventScroll: true });
}

const year = new Date().getFullYear();

// Lucide-style 24x24 stroke icons, drawn by hand (no icon package, no external files).
const ICON = {
    rate: 'M3 17l6-6 4 4 8-8M15 7h6v6',
    inventory: 'M21 8l-9-5-9 5v8l9 5 9-5V8zM3 8l9 5 9-5M12 13v8',
    pos: 'M6 2h12v20l-3-2-3 2-3-2-3 2V2zM9 7h6M9 11h6M9 15h3',
    karigar: 'M15 4l5 5-3 3-5-5 3-3zM12 7l-9 9v4h4l9-9M14 20h7',
    exchange: 'M4 12a8 8 0 0114-5.3L20 9M20 3v6h-6M20 12a8 8 0 01-14 5.3L4 15M4 21v-6h6',
    ledger: 'M4 4h12a3 3 0 013 3v14H7a3 3 0 01-3-3V4zM4 18a3 3 0 013-3h12M8 8h7',
    check: 'M5 12l4 4 10-10',
    clock: 'M12 3a9 9 0 100 18 9 9 0 000-18zM12 7v5l3 2',
    phone: 'M5 3h4l2 5-3 2a12 12 0 006 6l2-3 5 2v4a2 2 0 01-2 2A18 18 0 013 5a2 2 0 012-2z',
    chat: 'M21 12a8 8 0 01-11.6 7.1L3 21l1.9-6.4A8 8 0 1121 12z',
    mail: 'M3 5h18v14H3V5zM3 6l9 7 9-7',
    menu: 'M4 6h16M4 12h16M4 18h16',
    close: 'M6 6l12 12M18 6L6 18',
    device: 'M7 2h10a1 1 0 011 1v18a1 1 0 01-1 1H7a1 1 0 01-1-1V3a1 1 0 011-1zM11 18h2',
    shop: 'M3 9l2-5h14l2 5M3 9v11h18V9M3 9h18M9 20v-6h6v6',
    branches: 'M6 3v12M18 9a3 3 0 100-6 3 3 0 000 6zM6 21a3 3 0 100-6 3 3 0 000 6zM18 9a9 9 0 01-9 9',
    shield: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3zM9 12l2 2 4-4',
    lock: 'M6 11V8a6 6 0 0112 0v3M5 11h14v10H5V11zM12 15v2',
};
const FEATURES = [['rate', 'rate'], ['inventory', 'inventory'], ['pos', 'pos'], ['karigar', 'karigar'], ['exchange', 'exchange'], ['ledger', 'ledger']];
const KARATS = ['24K', '22K', '21K', '18K'];
const RATE_POINTS = ['p1', 'p2', 'p3', 'p4'];
const POS_LINES = ['l1', 'l2', 'l3', 'l4', 'l5', 'l6'];
const DETAIL = [
    { id: 'inventory', key: 'inv', icon: 'inventory', points: ['p1', 'p2', 'p3', 'p4'] },
    { id: 'purchase', key: 'purchase', icon: 'exchange', points: ['p1', 'p2', 'p3'], note: true },
    { id: 'manufacturing', key: 'mfg', icon: 'karigar', points: ['p1', 'p2', 'p3'] },
    { id: 'customers', key: 'cust', icon: 'ledger', points: ['p1', 'p2', 'p3', 'p4'], note: true },
];
const REPORTS = ['r1', 'r2', 'r3', 'r4', 'r5', 'r6'];
const ACCOUNTS = ['a1', 'a2', 'a3', 'a4'];
const WHY = [['p1', 'shop'], ['p2', 'chat'], ['p3', 'lock'], ['p4', 'shield'], ['p5', 'branches'], ['p6', 'device']];
const SOLUTIONS = [['shop', 'shop'], ['showroom', 'branches'], ['mfg', 'karigar']];
const NOT_YET = ['n1', 'n2', 'n3', 'n4', 'n5', 'n6', 'n7', 'n8', 'n9', 'n10'];
const FAQ = ['1', '2', '3', '4', '5'];
</script>

<template>
    <Head>
        <title>{{ `${t('landing.brand')} — ${t('landing.title')}` }}</title>
        <meta name="robots" content="index, follow">
    </Head>

    <div id="top" class="lp" :lang="lang">
        <a class="lp-skip" href="#main">{{ t('landing.skip') }}</a>

        <header class="lp-top">
            <div class="lp-wrap lp-top-in">
                <a href="#top" class="lp-brand" :aria-label="t('landing.brand')"><ZaylotixGoldMark :size="32" /></a>

                <nav id="lp-nav" class="lp-nav" :class="{ open: menuOpen }" :aria-label="t('landing.mainNav')">
                    <ul>
                        <li v-for="[id, key] in NAV" :key="id"><a :href="`#${id}`" @click="closeMenu">{{ t(key) }}</a></li>
                    </ul>
                </nav>

                <div class="lp-actions">
                    <div class="lp-lang" role="group" :aria-label="t('landing.langSwitch')">
                        <button type="button" :aria-pressed="lang === 'bn'" @click="setLang('bn')">বাং</button>
                        <button type="button" :aria-pressed="lang === 'en'" @click="setLang('en')">EN</button>
                    </div>
                    <button type="button" class="lp-btn lp-btn-dark lp-btn-sm" @click="goToSignIn">{{ t('landing.signIn') }}</button>
                    <button
                        ref="menuButton" type="button" class="lp-burger" aria-controls="lp-nav" :aria-expanded="menuOpen ? 'true' : 'false'"
                        :aria-label="t(menuOpen ? 'landing.menuClose' : 'landing.menuOpen')" @click="menuOpen = !menuOpen"
                    >
                        <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="menuOpen ? ICON.close : ICON.menu" /></svg>
                    </button>
                </div>
            </div>
        </header>

        <main id="main">
            <!-- 1 Hero -->
            <section class="lp-hero" aria-labelledby="hero-title">
                <div class="lp-wrap lp-hero-grid">
                    <div>
                        <p class="lp-eyebrow">{{ t('landing.hero.eyebrow') }}</p>
                        <h1 id="hero-title">{{ t('landing.hero.title') }}</h1>
                        <p class="lp-lead">{{ t('landing.hero.subtitle') }}</p>
                        <div class="lp-cta">
                            <a href="#contact" class="lp-btn lp-btn-gold">{{ t('landing.hero.demo') }}</a>
                            <a href="#features" class="lp-btn lp-btn-line">{{ t('landing.hero.features') }}</a>
                        </div>
                        <p class="lp-tagline">{{ t('landing.hero.tag') }}</p>
                        <img v-if="heroImage" :src="heroImage" class="lp-hero-img" :alt="t('landing.hero.imageAlt')" width="640" height="400" loading="lazy">
                    </div>

                    <section id="signin" class="lp-card" aria-labelledby="signin-title">
                        <h2 id="signin-title">{{ t('landing.form.title') }}</h2>
                        <p class="lp-muted">{{ t('login.subtitle') }}</p>

                        <div v-if="subscriptionExpired" class="lp-alert" role="alert">{{ t('login.subscriptionExpired') }}</div>

                        <form novalidate @submit.prevent="submit">
                            <label for="lp-login">{{ t('login.idLabel') }}</label>
                            <input
                                id="lp-login" ref="loginInput" v-model="form.login" name="login" autocomplete="username"
                                :aria-invalid="form.errors.login ? 'true' : 'false'" :aria-describedby="form.errors.login ? 'lp-err' : undefined"
                            >

                            <label for="lp-password">{{ t('login.passwordLabel') }}</label>
                            <div class="lp-pw">
                                <input
                                    id="lp-password" v-model="form.password" name="password"
                                    :type="showPassword ? 'text' : 'password'" autocomplete="current-password"
                                >
                                <button
                                    type="button" class="lp-eye" :aria-pressed="showPassword"
                                    :aria-label="t(showPassword ? 'login.hidePassword' : 'login.showPassword')"
                                    @click="showPassword = !showPassword"
                                >
                                    <svg viewBox="0 0 24 24" aria-hidden="true">
                                        <path d="M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12z" /><circle cx="12" cy="12" r="3" />
                                        <path v-if="showPassword" d="M4 4l16 16" />
                                    </svg>
                                </button>
                            </div>

                            <p v-if="form.errors.login" id="lp-err" class="lp-error" role="alert">{{ form.errors.login }}</p>
                            <p v-if="form.errors.password" class="lp-error" role="alert">{{ form.errors.password }}</p>

                            <label class="lp-remember">
                                <input v-model="form.remember" type="checkbox" name="remember">
                                <span>{{ t('login.remember') }}</span>
                            </label>

                            <button class="lp-btn lp-btn-dark lp-btn-block" type="submit" :disabled="form.processing">
                                <Spinner v-if="form.processing" /><span v-else>{{ t('login.submit') }}</span>
                            </button>
                        </form>
                        <p class="lp-small">{{ t('landing.form.needAccount') }}</p>
                        <a class="lp-admin" href="/admin/login">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.lock" /></svg>
                            {{ t('landing.form.adminLink') }}
                        </a>
                    </section>
                </div>
            </section>

            <!-- 2 Key features -->
            <section id="features" class="lp-section" aria-labelledby="features-title">
                <div class="lp-wrap">
                    <h2 id="features-title" class="lp-h2">{{ t('landing.features.title') }}</h2>
                    <p class="lp-sub">{{ t('landing.features.subtitle') }}</p>
                    <ul class="lp-grid3">
                        <li v-for="[k, icon] in FEATURES" :key="k" class="lp-tile">
                            <span class="lp-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON[icon]" /></svg></span>
                            <h3>{{ t(`landing.f.${k}.t`) }}</h3>
                            <p>{{ t(`landing.f.${k}.d`) }}</p>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- 3 Gold rate (emphasised) -->
            <section id="gold-rate" class="lp-section lp-feature-band" aria-labelledby="rate-title">
                <div class="lp-wrap lp-split">
                    <div>
                        <p class="lp-eyebrow">{{ t('landing.rate.eyebrow') }}</p>
                        <h2 id="rate-title" class="lp-h2 lp-left lp-big">{{ t('landing.rate.title') }}</h2>
                        <p class="lp-lead">{{ t('landing.rate.lead') }}</p>
                        <ul class="lp-checks">
                            <li v-for="p in RATE_POINTS" :key="p"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.check" /></svg>{{ t(`landing.rate.${p}`) }}</li>
                        </ul>
                        <p class="lp-note">{{ t('landing.rate.note') }}</p>
                    </div>
                    <div class="lp-panel" aria-hidden="true">
                        <p class="lp-panel-h">{{ t('landing.rate.board') }}</p>
                        <div v-for="k in KARATS" :key="k" class="lp-rate-row">
                            <span class="lp-karat">{{ k }}</span>
                            <span class="lp-rate-line" />
                            <span class="lp-chip">{{ t('landing.rate.approved') }}</span>
                        </div>
                        <p class="lp-panel-f"><svg viewBox="0 0 24 24"><path :d="ICON.clock" /></svg>{{ t('landing.rate.history') }}</p>
                    </div>
                </div>
            </section>

            <!-- 4 POS (emphasised) -->
            <section id="pos" class="lp-section" aria-labelledby="pos-title">
                <div class="lp-wrap lp-split lp-split-rev">
                    <div>
                        <p class="lp-eyebrow">{{ t('landing.pos.eyebrow') }}</p>
                        <h2 id="pos-title" class="lp-h2 lp-left lp-big">{{ t('landing.pos.title') }}</h2>
                        <p class="lp-lead">{{ t('landing.pos.lead') }}</p>
                        <ul class="lp-checks">
                            <li v-for="p in ['p1', 'p2', 'p3']" :key="p"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.check" /></svg>{{ t(`landing.pos.${p}`) }}</li>
                        </ul>
                    </div>
                    <div class="lp-panel" aria-hidden="true">
                        <p class="lp-panel-h">{{ t('landing.pos.calc') }}</p>
                        <p v-for="l in POS_LINES" :key="l" class="lp-calc-row">{{ t(`landing.pos.${l}`) }}</p>
                        <p class="lp-calc-row lp-calc-total">{{ t('landing.pos.total') }}</p>
                    </div>
                </div>
            </section>

            <!-- 5–8 Inventory, purchase, manufacturing, customers -->
            <div class="lp-section lp-tint">
                <div class="lp-wrap lp-grid2">
                    <section v-for="d in DETAIL" :id="d.id" :key="d.id" class="lp-tile lp-tile-lg" :aria-labelledby="`${d.id}-title`">
                        <span class="lp-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON[d.icon]" /></svg></span>
                        <h2 :id="`${d.id}-title`" class="lp-h3">{{ t(`landing.${d.key}.title`) }}</h2>
                        <ul class="lp-checks lp-checks-sm">
                            <li v-for="p in d.points" :key="p"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.check" /></svg>{{ t(`landing.${d.key}.${p}`) }}</li>
                        </ul>
                        <p v-if="d.note" class="lp-note">{{ t(`landing.${d.key}.note`) }}</p>
                    </section>
                </div>
            </div>

            <!-- 9 Reports & accounting -->
            <section id="reports" class="lp-section" aria-labelledby="reports-title">
                <div class="lp-wrap">
                    <h2 id="reports-title" class="lp-h2">{{ t('landing.reports.title') }}</h2>
                    <p class="lp-sub">{{ t('landing.reports.lead') }}</p>
                    <div class="lp-grid2">
                        <div class="lp-tile">
                            <ul class="lp-pills">
                                <li v-for="r in REPORTS" :key="r">{{ t(`landing.reports.${r}`) }}</li>
                            </ul>
                            <p class="lp-note">{{ t('landing.reports.csv') }}</p>
                        </div>
                        <div class="lp-tile">
                            <h3>{{ t('landing.reports.acc') }}</h3>
                            <ul class="lp-pills">
                                <li v-for="a in ACCOUNTS" :key="a">{{ t(`landing.reports.${a}`) }}</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </section>

            <!-- 10 Mobile -->
            <section class="lp-section lp-tint" aria-labelledby="mobile-title">
                <div class="lp-wrap lp-mobile">
                    <span class="lp-ico lp-ico-lg"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.device" /></svg></span>
                    <div>
                        <h2 id="mobile-title" class="lp-h2 lp-left">{{ t('landing.mobile.title') }}</h2>
                        <p class="lp-lead">{{ t('landing.mobile.lead') }}</p>
                    </div>
                </div>
            </section>

            <!-- Solutions -->
            <section id="solutions" class="lp-section" aria-labelledby="solutions-title">
                <div class="lp-wrap">
                    <h2 id="solutions-title" class="lp-h2">{{ t('landing.solutions.title') }}</h2>
                    <ul class="lp-grid3">
                        <li v-for="[k, icon] in SOLUTIONS" :key="k" class="lp-tile">
                            <span class="lp-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON[icon]" /></svg></span>
                            <h3>{{ t(`landing.solutions.${k}.t`) }}</h3>
                            <p>{{ t(`landing.solutions.${k}.d`) }}</p>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- 11 Why -->
            <section id="why" class="lp-section lp-tint" aria-labelledby="why-title">
                <div class="lp-wrap">
                    <h2 id="why-title" class="lp-h2">{{ t('landing.why.title') }}</h2>
                    <ul class="lp-grid3 lp-why">
                        <li v-for="[k, icon] in WHY" :key="k">
                            <span class="lp-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON[icon]" /></svg></span>
                            <div>
                                <h3>{{ t(`landing.why.${k}.t`) }}</h3>
                                <p>{{ t(`landing.why.${k}.d`) }}</p>
                            </div>
                        </li>
                    </ul>
                </div>
            </section>

            <!-- Not yet available (the only place unbuilt features are named) -->
            <section id="not-yet" class="lp-section lp-section-sm" aria-labelledby="notyet-title">
                <div class="lp-wrap">
                    <div class="lp-notyet">
                        <h2 id="notyet-title" class="lp-h3">{{ t('landing.notyet.title') }}</h2>
                        <p class="lp-muted">{{ t('landing.notyet.lead') }}</p>
                        <ul>
                            <li v-for="n in NOT_YET" :key="n">{{ t(`landing.notyet.${n}`) }}</li>
                        </ul>
                    </div>
                </div>
            </section>

            <!-- 12 FAQ -->
            <section id="faq" class="lp-section" aria-labelledby="faq-title">
                <div class="lp-wrap lp-narrow">
                    <h2 id="faq-title" class="lp-h2">{{ t('landing.faq.title') }}</h2>
                    <details v-for="n in FAQ" :key="n" class="lp-faq">
                        <summary>{{ t(`landing.faq.q${n}`) }}</summary>
                        <p>{{ t(`landing.faq.a${n}`) }}</p>
                    </details>
                </div>
            </section>

            <!-- 13 Final CTA -->
            <section class="lp-section lp-final" aria-labelledby="cta-title">
                <div class="lp-wrap lp-narrow lp-centered">
                    <h2 id="cta-title" class="lp-h2">{{ t('landing.cta.title') }}</h2>
                    <p class="lp-lead">{{ t('landing.cta.lead') }}</p>
                    <div class="lp-cta lp-cta-center">
                        <a :href="waLink()" class="lp-btn lp-btn-gold" target="_blank" rel="noopener">{{ t('landing.cta.demo') }}</a>
                        <a href="#contact" class="lp-btn lp-btn-line">{{ t('landing.cta.team') }}</a>
                    </div>
                </div>
            </section>

            <!-- Contact -->
            <section id="contact" class="lp-section" aria-labelledby="contact-title">
                <div class="lp-wrap">
                    <h2 id="contact-title" class="lp-h2">{{ t('landing.contact.title') }}</h2>
                    <p class="lp-sub">{{ t('landing.contact.lead') }}</p>
                    <ul class="lp-grid3 lp-contact">
                        <li class="lp-tile">
                            <span class="lp-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.phone" /></svg></span>
                            <h3>{{ t('landing.contact.phone') }}</h3>
                            <a :href="PHONE_TEL">{{ PHONE_DISPLAY }}</a>
                        </li>
                        <li class="lp-tile">
                            <span class="lp-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.chat" /></svg></span>
                            <h3>{{ t('landing.contact.whatsapp') }}</h3>
                            <a :href="waLink()" target="_blank" rel="noopener">{{ t('landing.contact.whatsappCta') }}</a>
                        </li>
                        <li class="lp-tile">
                            <span class="lp-ico"><svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.mail" /></svg></span>
                            <h3>{{ t('landing.contact.email') }}</h3>
                            <a :href="`mailto:${EMAIL}`">{{ EMAIL }}</a>
                        </li>
                    </ul>
                </div>
            </section>
        </main>

        <footer class="lp-foot">
            <div class="lp-wrap lp-foot-in">
                <ZaylotixGoldMark :size="24" />
                <span>{{ t('landing.footer.tag') }}</span>
                <span>{{ t('landing.footer.copy', { year }) }}</span>
            </div>
        </footer>
    </div>
</template>

<style scoped>
.lp {
    --gold: #C8A951;        /* decorative champagne */
    --gold-soft: #F6EFDC;
    --gold-tx: #7A6018;     /* text/links: about 5.7:1 on white */
    --ink: #1F2328;
    --mut: #565B63;         /* about 6.9:1 on white */
    --line: #E9E3D4;
    --paper: #FFFFFF;
    --warm: #FBF8F1;
    color-scheme: light;
    min-height: 100vh;
    background: var(--warm);
    color: var(--ink);
    overflow-x: hidden;
    font-size: 16px;
    line-height: 1.65;
}
.lp-wrap { max-width: 1160px; margin: 0 auto; padding: 0 16px; }
@media (min-width: 768px) { .lp-wrap { padding: 0 32px; } }
.lp-narrow { max-width: 820px; }
.lp-centered { text-align: center; }

.lp-skip { position: absolute; left: -9999px; top: 8px; z-index: 50; background: var(--paper); color: var(--ink); padding: 8px 14px; border-radius: 8px; }
.lp-skip:focus { left: 16px; }
.lp :focus-visible { outline: 3px solid var(--gold-tx); outline-offset: 2px; }
.lp a { color: var(--gold-tx); }
.lp svg { fill: none; stroke: currentColor; stroke-width: 1.75; stroke-linecap: round; stroke-linejoin: round; }

/* header */
.lp-top { position: sticky; top: 0; z-index: 30; background: rgba(251, 248, 241, .94); border-bottom: 1px solid var(--line); }
.lp-top-in { display: flex; align-items: center; justify-content: space-between; gap: 10px; min-height: 64px; position: relative; }
.lp-brand { text-decoration: none; min-width: 0; }
.lp-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.lp-lang { display: inline-flex; border: 1px solid var(--line); border-radius: 999px; padding: 2px; background: var(--paper); }
.lp-lang button { border: 0; background: none; color: var(--mut); font-weight: 700; font-size: 13px; padding: 4px 10px; border-radius: 999px; cursor: pointer; min-height: 32px; }
.lp-lang button[aria-pressed="true"] { background: var(--ink); color: #fff; }
.lp-burger { display: inline-grid; place-items: center; width: 42px; height: 42px; border: 1px solid var(--line); border-radius: 10px; background: var(--paper); color: var(--ink); cursor: pointer; }
.lp-burger svg { width: 22px; height: 22px; }
.lp-nav { display: none; }
.lp-nav.open { display: block; position: absolute; top: 100%; left: 0; right: 0; background: var(--paper); border-bottom: 1px solid var(--line); box-shadow: 0 12px 24px rgba(31, 35, 40, .08); }
.lp-nav ul { list-style: none; margin: 0; padding: 8px 16px 14px; }
.lp-nav a { display: block; padding: 12px 4px; color: var(--ink); text-decoration: none; font-weight: 600; border-bottom: 1px solid var(--line); }
.lp-nav a:hover { color: var(--gold-tx); }
@media (max-width: 380px) { .lp-actions .lp-btn-sm { padding: 6px 10px; } .lp-lang button { padding: 4px 7px; } }
@media (min-width: 1024px) {
    .lp-burger { display: none; }
    .lp-nav, .lp-nav.open { display: block; position: static; box-shadow: none; border: 0; background: none; }
    .lp-nav ul { display: flex; gap: 4px; padding: 0; }
    .lp-nav a { border: 0; padding: 8px 12px; border-radius: 8px; font-size: 15px; }
}

/* buttons */
.lp-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; border-radius: 10px; padding: 12px 22px; font-weight: 700; font-size: 15px; text-decoration: none; border: 1px solid transparent; cursor: pointer; min-height: 46px; transition: background-color .15s ease, border-color .15s ease; }
.lp .lp-btn-gold { background: var(--gold); color: var(--ink); }
.lp .lp-btn-gold:hover { background: #B8963A; }
.lp .lp-btn-dark { background: var(--ink); color: #fff; }
.lp .lp-btn-dark:hover { background: #33383F; }
.lp-btn-dark:disabled { opacity: .7; cursor: wait; }
.lp .lp-btn-line { background: var(--paper); color: var(--ink); border-color: #CFC6B0; }
.lp .lp-btn-line:hover { border-color: var(--gold-tx); }
.lp-btn-sm { padding: 6px 14px; min-height: 38px; font-size: 14px; }
.lp-btn-block { width: 100%; margin-top: 6px; }
.lp-cta { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 18px; }
.lp-cta-center { justify-content: center; }

/* type */
.lp h1 { font-family: var(--font-display, inherit); font-size: clamp(28px, 5.6vw, 48px); line-height: 1.2; margin: 0 0 18px; letter-spacing: -.01em; }
.lp-h2 { font-family: var(--font-display, inherit); font-size: clamp(24px, 3.6vw, 34px); line-height: 1.25; text-align: center; margin: 0 0 10px; }
.lp-big { font-size: clamp(26px, 4.4vw, 40px); }
.lp-left { text-align: left; }
.lp-h3 { font-size: 20px; margin: 12px 0 10px; line-height: 1.3; }
.lp-sub { text-align: center; color: var(--mut); margin: 0 auto 36px; max-width: 60ch; }
.lp-lead { font-size: clamp(16px, 2vw, 18px); color: var(--mut); margin: 0 0 24px; max-width: 62ch; }
.lp-centered .lp-lead { margin-left: auto; margin-right: auto; }
.lp-eyebrow { color: var(--gold-tx); font-weight: 700; font-size: 13px; letter-spacing: .08em; text-transform: uppercase; margin: 0 0 12px; }
.lp-tagline { color: var(--mut); font-weight: 600; font-size: 14px; letter-spacing: .04em; margin: 0; }
.lp-muted { color: var(--mut); margin: 0 0 18px; font-size: 14px; }
.lp-note { color: var(--mut); font-size: 14px; margin: 14px 0 0; padding-left: 12px; border-left: 3px solid var(--gold); }

/* sections */
.lp-hero { padding: 40px 0 56px; background: linear-gradient(180deg, #FFFDF8, var(--warm)); }
.lp-hero-grid { display: grid; gap: 36px; align-items: center; }
@media (min-width: 960px) { .lp-hero { padding: 80px 0 96px; } .lp-hero-grid { grid-template-columns: 1.2fr .8fr; gap: 64px; } }
.lp-hero-img { display: block; width: 100%; height: auto; border-radius: 14px; margin-top: 28px; }
.lp-section { padding: 56px 0; }
.lp-section-sm { padding: 32px 0; }
@media (min-width: 960px) { .lp-section { padding: 88px 0; } .lp-section-sm { padding: 48px 0; } }
.lp-tint { background: var(--paper); border-top: 1px solid var(--line); border-bottom: 1px solid var(--line); }
.lp-feature-band { background: var(--paper); border-top: 1px solid var(--line); border-bottom: 1px solid var(--line); }

.lp-grid3, .lp-grid2 { list-style: none; padding: 0; margin: 0; display: grid; gap: 16px; grid-template-columns: 1fr; }
@media (min-width: 640px) { .lp-grid3, .lp-grid2 { grid-template-columns: repeat(2, 1fr); } }
@media (min-width: 960px) { .lp-grid3 { grid-template-columns: repeat(3, 1fr); gap: 20px; } .lp-grid2 { gap: 20px; } }
.lp-tile { background: var(--paper); border: 1px solid var(--line); border-radius: 14px; padding: 22px; min-width: 0; }
.lp-tint .lp-tile { background: var(--warm); }
.lp-tile-lg { padding: 26px; }
.lp-tile h3 { font-size: 17px; margin: 12px 0 4px; }
.lp-tile p { margin: 0; color: var(--mut); font-size: 15px; }
.lp-ico { display: inline-grid; place-items: center; width: 44px; height: 44px; border-radius: 10px; background: var(--gold-soft); color: var(--gold-tx); flex-shrink: 0; }
.lp-ico svg { width: 22px; height: 22px; }
.lp-ico-lg { width: 64px; height: 64px; }
.lp-ico-lg svg { width: 30px; height: 30px; }

.lp-split { display: grid; gap: 36px; align-items: center; }
@media (min-width: 960px) { .lp-split { grid-template-columns: 1.1fr .9fr; gap: 64px; } .lp-split-rev > :first-child { order: 2; } }
.lp-checks { list-style: none; padding: 0; margin: 0; display: grid; gap: 10px; }
.lp-checks li { display: flex; gap: 10px; align-items: flex-start; font-weight: 600; }
.lp-checks svg { width: 20px; height: 20px; color: var(--gold-tx); flex-shrink: 0; margin-top: 3px; stroke-width: 2.25; }
.lp-checks-sm li { font-weight: 500; font-size: 15px; }

.lp-panel { background: var(--warm); border: 1px solid var(--line); border-radius: 16px; padding: 24px; box-shadow: 0 1px 0 var(--line), 0 18px 40px rgba(31, 35, 40, .06); }
.lp-feature-band .lp-panel { background: var(--warm); }
.lp-panel-h { font-weight: 700; margin: 0 0 14px; font-size: 14px; letter-spacing: .06em; text-transform: uppercase; color: var(--gold-tx); }
.lp-rate-row { display: flex; align-items: center; gap: 12px; padding: 14px 0; border-bottom: 1px solid var(--line); }
.lp-karat { font-weight: 800; font-size: 22px; min-width: 56px; }
.lp-rate-line { flex: 1; height: 8px; border-radius: 4px; background: var(--gold-soft); }
.lp-chip { font-size: 12px; font-weight: 700; color: var(--gold-tx); border: 1px solid var(--gold); border-radius: 999px; padding: 2px 10px; white-space: nowrap; }
.lp-panel-f { display: flex; align-items: center; gap: 8px; margin: 14px 0 0; color: var(--mut); font-size: 14px; }
.lp-panel-f svg { width: 18px; height: 18px; }
.lp-calc-row { margin: 0; padding: 10px 0; border-bottom: 1px dashed var(--line); font-weight: 500; }
.lp-calc-total { border-bottom: 0; border-top: 2px solid var(--ink); margin-top: 6px; font-weight: 800; font-size: 18px; }

.lp-pills { list-style: none; padding: 0; margin: 0; display: flex; flex-wrap: wrap; gap: 8px; }
.lp-pills li { border: 1px solid var(--line); background: var(--warm); border-radius: 999px; padding: 6px 14px; font-weight: 600; font-size: 14px; }
.lp-tile > h3:first-child { margin-top: 0; margin-bottom: 12px; }

.lp-mobile { display: flex; gap: 24px; align-items: flex-start; }
@media (max-width: 560px) { .lp-mobile { flex-direction: column; } }

.lp-why li { display: flex; gap: 14px; align-items: flex-start; }
.lp-why h3 { font-size: 17px; margin: 0 0 4px; }
.lp-why p { margin: 0; color: var(--mut); font-size: 15px; }

.lp-notyet { border: 1px dashed #BFB59C; border-radius: 14px; padding: 22px; background: var(--paper); }
.lp-notyet .lp-h3 { margin-top: 0; }
.lp-notyet ul { margin: 0; padding-left: 20px; color: var(--mut); font-size: 15px; columns: 1; }
@media (min-width: 768px) { .lp-notyet ul { columns: 2; column-gap: 40px; } }
.lp-notyet li { margin-bottom: 6px; break-inside: avoid; }

.lp-faq { background: var(--paper); border: 1px solid var(--line); border-radius: 12px; margin-bottom: 10px; }
.lp-faq summary { cursor: pointer; padding: 16px 18px; font-weight: 700; list-style-position: inside; }
.lp-faq p { margin: 0; padding: 0 18px 16px; color: var(--mut); }

.lp-final { background: var(--gold-soft); }
.lp-contact a { font-weight: 700; word-break: break-word; }

/* sign-in card */
.lp-card { background: var(--paper); border: 1px solid var(--line); border-top: 3px solid var(--gold); border-radius: 16px; padding: 24px 20px; box-shadow: 0 18px 40px rgba(31, 35, 40, .07); min-width: 0; }
@media (min-width: 480px) { .lp-card { padding: 30px 28px; } }
.lp-card h2 { font-size: 21px; margin: 0 0 4px; }
.lp-card label { display: block; font-weight: 700; font-size: 14px; margin: 0 0 6px; }
.lp-card input:not([type="checkbox"]) { width: 100%; box-sizing: border-box; min-height: 46px; padding: 10px 14px; border-radius: 10px; border: 1px solid #CFC6B0; background: #fff; color: var(--ink); font-size: 16px; margin-bottom: 14px; }
.lp-card input:focus { border-color: var(--gold-tx); outline: 3px solid rgba(200, 169, 81, .45); outline-offset: 0; }
.lp-pw { position: relative; }
.lp-pw input { padding-right: 50px !important; }
.lp-eye { position: absolute; right: 4px; top: 4px; width: 40px; height: 38px; border: 0; background: none; color: var(--mut); cursor: pointer; border-radius: 8px; display: grid; place-items: center; }
.lp-eye svg { width: 20px; height: 20px; }
.lp-error { color: #B42318; font-size: 13px; font-weight: 600; margin: -6px 0 12px; }
.lp-alert { background: #FEF3F2; color: #B42318; border: 1px solid #F3B8B2; border-radius: 10px; padding: 10px 12px; font-size: 13px; font-weight: 600; margin-bottom: 14px; }
.lp-card .lp-remember { display: flex; align-items: center; gap: 8px; font-weight: 600; margin: 0 0 14px; cursor: pointer; }
.lp-remember input { width: 18px; height: 18px; accent-color: var(--ink); }
.lp-small { font-size: 13px; color: var(--mut); margin: 16px 0 8px; text-align: center; }
.lp-admin { display: flex; align-items: center; justify-content: center; gap: 6px; font-size: 13px; }
.lp-admin svg { width: 16px; height: 16px; }

.lp-foot { border-top: 1px solid var(--line); padding: 28px 0; color: var(--mut); font-size: 14px; background: var(--paper); }
.lp-foot-in { display: flex; flex-wrap: wrap; gap: 12px 28px; align-items: center; justify-content: space-between; }

@media (prefers-reduced-motion: reduce) {
    .lp *, .lp *::before, .lp *::after { transition: none !important; animation: none !important; scroll-behavior: auto !important; }
}
</style>
