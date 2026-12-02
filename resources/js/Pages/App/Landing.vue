<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';
import ZaylotixMark from '@/Components/ZaylotixMark.vue';
import Spinner from '@/Components/Spinner.vue';
import { useI18n } from '@/composables/useI18n';
import { translations } from '@/i18n';

// Public home page at "/" for signed-out visitors (RootController). The sign-in card posts to the same throttled
// login.store route as the dedicated /login page (App/Auth/Login.vue), so rate limiting and CSRF are identical.
// No business data reaches this page: the only prop is the subscription-expired flash flag the login page also gets.
defineProps({ subscriptionExpired: Boolean });

// The page's own language switch: nobody is signed in, so the choice lives in the browser (same key as useI18n).
const lang = ref(useI18n().lang.value === 'en' ? 'en' : 'bn');
function t(key, vars) {
    let str = translations[key]?.[lang.value] ?? translations[key]?.bn ?? key;
    for (const [k, v] of Object.entries(vars || {})) str = str.replaceAll(`{${k}}`, v);
    return str;
}
function setLang(value) {
    lang.value = value;
    try { localStorage.setItem('zaylotix_lang', value); } catch { /* private mode: the toggle still works for this visit */ }
    if (typeof document !== 'undefined') document.documentElement.lang = value;
}

const showPassword = ref(false);
const form = useForm({ login: '', password: '', remember: true });
function submit() {
    form.post(route('login.store'), { onFinish: () => form.reset('password') });
}

const loginInput = ref(null);
function goToSignIn() {
    const card = document.getElementById('signin');
    const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    card?.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
    loginInput.value?.focus({ preventScroll: true });
}

const year = new Date().getFullYear();

// Hand-drawn 24x24 stroke icons (no icon font, no external images).
const ICON = {
    rates: 'M3 17l5-5 4 4 8-8M15 8h5v5',
    weight: 'M12 3v18M5 21h14M4 8h16M7 8l-3 6a3 3 0 006 0L7 8zm10 0l-3 6a3 3 0 006 0l-3-6z',
    stock: 'M4 7l8-4 8 4v10l-8 4-8-4V7zm0 0l8 4 8-4M12 11v10',
    pos: 'M6 3h12v18l-3-2-3 2-3-2-3 2V3zm3 5h6M9 12h6M9 16h3',
    oldgold: 'M4 12a8 8 0 0114-5.3M20 12a8 8 0 01-14 5.3M18 3v4h-4M6 21v-4h4',
    ledger: 'M5 4h11a3 3 0 013 3v13H8a3 3 0 01-3-3V4zm0 13a3 3 0 013-3h11M9 8h6',
    mortgage: 'M6 11V8a6 6 0 0112 0v3M5 11h14v10H5V11zm7 4v2',
    karigar: 'M14 4l6 6-3 3-6-6 3-3zm-3 3L3 15v3h3l8-8M15 17h6',
    orders: 'M4 5h16v14H4V5zm0 4h16M8 13h4M8 16h7',
    halkhata: 'M6 8a6 6 0 0112 0c0 7 3 8 3 8H3s3-1 3-8zm4 12a2 2 0 004 0',
    accounts: 'M4 20V10M10 20V4M16 20v-7M22 20H2',
    staff: 'M9 11a4 4 0 100-8 4 4 0 000 8zm-7 10a7 7 0 0114 0M17 11a3 3 0 000-6M22 21a5 5 0 00-4-5',
    audit: 'M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6l8-3zm-3 9l2 2 4-4',
};
const FEATURES = ['rates', 'weight', 'stock', 'pos', 'oldgold', 'ledger', 'mortgage', 'karigar', 'orders', 'halkhata', 'accounts', 'staff', 'audit'];
</script>

<template>
    <Head>
        <title>{{ `${t('landing.brand')} — ${t('landing.title')}` }}</title>
        <meta name="description" :content="t('landing.metaDescription')">
        <meta name="robots" content="index, follow">
    </Head>

    <div class="lp" :lang="lang">
        <a class="lp-skip" href="#signin" @click.prevent="goToSignIn">{{ t('landing.skip') }}</a>

        <header class="lp-top">
            <div class="lp-wrap lp-top-in">
                <a href="/" class="lp-logo">
                    <ZaylotixMark :size="38" />
                    <span>
                        <strong>{{ t('landing.brand') }}</strong>
                        <small>{{ t('landing.slogan') }}</small>
                    </span>
                </a>
                <nav class="lp-top-actions" :aria-label="t('landing.mainNav')">
                    <div class="lp-lang" role="group" :aria-label="t('landing.langSwitch')">
                        <button type="button" :aria-pressed="lang === 'bn'" @click="setLang('bn')">বাং</button>
                        <button type="button" :aria-pressed="lang === 'en'" @click="setLang('en')">EN</button>
                    </div>
                    <button type="button" class="lp-btn lp-btn-primary lp-btn-sm" @click="goToSignIn">{{ t('landing.signIn') }}</button>
                </nav>
            </div>
        </header>

        <main>
            <section class="lp-hero">
                <div class="lp-wrap lp-hero-grid">
                    <div class="lp-hero-copy">
                        <p class="lp-eyebrow">{{ t('landing.hero.eyebrow') }}</p>
                        <h1>{{ t('landing.hero.title') }}</h1>
                        <p class="lp-lead">{{ t('landing.hero.subtitle') }}</p>
                        <div class="lp-cta">
                            <button type="button" class="lp-btn lp-btn-primary" @click="goToSignIn">{{ t('landing.hero.cta') }}</button>
                            <a href="#features" class="lp-btn lp-btn-ghost">{{ t('landing.hero.secondary') }}</a>
                        </div>
                        <ul class="lp-points">
                            <li v-for="p in ['point1', 'point2', 'point3']" :key="p">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12l4 4 10-10" /></svg>
                                {{ t(`landing.hero.${p}`) }}
                            </li>
                        </ul>
                        <!-- gem + balance illustration, drawn inline -->
                        <svg class="lp-illus" viewBox="0 0 320 120" aria-hidden="true">
                            <defs>
                                <linearGradient id="lpGem" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#2ECC80" /><stop offset="1" stop-color="#127A4A" /></linearGradient>
                                <linearGradient id="lpGold" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#F7B267" /><stop offset="1" stop-color="#F26A1B" /></linearGradient>
                            </defs>
                            <path d="M40 30h60l18 22-48 52-48-52z" fill="url(#lpGem)" />
                            <path d="M22 52h96M52 30l18 74 18-74M40 30l12 22M100 30l-12 22" stroke="#fff" stroke-opacity=".55" stroke-width="2" fill="none" />
                            <g stroke="currentColor" stroke-width="3" fill="none" stroke-linecap="round" opacity=".7">
                                <path d="M230 18v86M196 108h68M180 36h100" />
                                <path d="M180 36l-18 36h36zM280 36l-18 36h36z" />
                            </g>
                            <path d="M162 72a18 8 0 0036 0z" fill="url(#lpGold)" />
                            <path d="M262 72a18 8 0 0036 0z" fill="url(#lpGold)" />
                            <circle cx="230" cy="16" r="5" fill="url(#lpGold)" />
                        </svg>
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

                            <button class="lp-btn lp-btn-primary lp-btn-block" type="submit" :disabled="form.processing">
                                <Spinner v-if="form.processing" /><span v-else>{{ t('login.submit') }}</span>
                            </button>
                        </form>
                        <p class="lp-small">{{ t('landing.form.needAccount') }}</p>
                        <a class="lp-admin" href="/admin/login">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.mortgage" /></svg>
                            {{ t('landing.form.adminLink') }}
                        </a>
                    </section>
                </div>
            </section>

            <section id="features" class="lp-section" aria-labelledby="features-title">
                <div class="lp-wrap">
                    <h2 id="features-title" class="lp-h2">{{ t('landing.features.title') }}</h2>
                    <p class="lp-muted lp-center">{{ t('landing.features.subtitle') }}</p>
                    <ul class="lp-grid">
                        <li v-for="f in FEATURES" :key="f" class="lp-feature">
                            <span class="lp-ico" :class="{ 'lp-ico-alt': FEATURES.indexOf(f) % 2 }">
                                <svg viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON[f]" /></svg>
                            </span>
                            <h3>{{ t(`landing.f.${f}.t`) }}</h3>
                            <p>{{ t(`landing.f.${f}.d`) }}</p>
                        </li>
                    </ul>
                </div>
            </section>

            <section class="lp-section lp-how" aria-labelledby="how-title">
                <div class="lp-wrap">
                    <h2 id="how-title" class="lp-h2">{{ t('landing.how.title') }}</h2>
                    <ol class="lp-steps">
                        <li v-for="(s, i) in ['s1', 's2', 's3']" :key="s">
                            <span class="lp-num">{{ i + 1 }}</span>
                            <h3>{{ t(`landing.how.${s}.t`) }}</h3>
                            <p>{{ t(`landing.how.${s}.d`) }}</p>
                        </li>
                    </ol>
                </div>
            </section>

            <section class="lp-section" aria-labelledby="trust-title">
                <div class="lp-wrap lp-trust">
                    <svg class="lp-trust-ico" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICON.audit" /></svg>
                    <div>
                        <h2 id="trust-title" class="lp-h2 lp-left">{{ t('landing.trust.title') }}</h2>
                        <ul>
                            <li>{{ t('landing.trust.p1') }}</li>
                            <li>{{ t('landing.trust.p2') }}</li>
                            <li>{{ t('landing.trust.p3') }}</li>
                        </ul>
                    </div>
                </div>
            </section>
        </main>

        <footer class="lp-foot">
            <div class="lp-wrap lp-foot-in">
                <span class="lp-logo lp-logo-sm"><ZaylotixMark :size="24" /> <strong>{{ t('landing.footer.copy', { year }) }}</strong></span>
                <span>{{ t('landing.footer.access') }}</span>
                <span>{{ t('landing.footer.product') }}</span>
            </div>
        </footer>
    </div>
</template>

<style scoped>
.lp {
    --lp-em: #127A4A;          /* emerald for text/buttons on light: 5.6:1 on white */
    --lp-em-btn: #147A4B;
    --lp-or: #B8480C;          /* orange for text on light: 4.9:1 */
    --lp-warm: #FBF6EC;        /* gold-tinted neutral */
    --lp-warm2: #F5EBD7;
    min-height: 100vh;
    background: var(--bg);
    color: var(--tx);
    overflow-x: hidden;
    font-size: 15px;
    line-height: 1.6;
}
:global(:root[data-theme="dark"]) .lp { --lp-em: #2ECC80; --lp-or: #FF9A5C; --lp-warm: #1A1828; --lp-warm2: #221F33; }
@media (prefers-color-scheme: dark) {
    :global(:root:not([data-theme="light"])) .lp { --lp-em: #2ECC80; --lp-or: #FF9A5C; --lp-warm: #1A1828; --lp-warm2: #221F33; }
}
.lp-wrap { max-width: 1160px; margin: 0 auto; padding: 0 16px; }
@media (min-width: 768px) { .lp-wrap { padding: 0 32px; } }

.lp-skip { position: absolute; left: -9999px; top: 8px; z-index: 50; background: var(--panel); color: var(--tx); padding: 8px 14px; border-radius: 10px; }
.lp-skip:focus { left: 16px; }

.lp :focus-visible { outline: 3px solid var(--lp-or); outline-offset: 2px; }

.lp-top { position: sticky; top: 0; z-index: 20; background: color-mix(in srgb, var(--bg) 88%, transparent); backdrop-filter: blur(10px); border-bottom: 1px solid var(--line); }
.lp-top-in { display: flex; align-items: center; justify-content: space-between; gap: 10px; min-height: 64px; }
.lp-logo { display: flex; align-items: center; gap: 10px; color: var(--tx); text-decoration: none; min-width: 0; }
.lp-logo span { display: flex; flex-direction: column; line-height: 1.2; min-width: 0; }
.lp-logo strong { font-family: var(--font-display); font-size: 15px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.lp-logo small { color: var(--lp-or); font-size: 11.5px; font-weight: 700; }
.lp-logo-sm { display: inline-flex; gap: 8px; }
@media (max-width: 420px) { .lp-top .lp-logo small { display: none; } .lp-top .lp-logo strong { font-size: 13.5px; } }
.lp-top-actions { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
.lp-lang { display: inline-flex; border: 1px solid var(--line2); border-radius: 999px; padding: 2px; }
.lp-lang button { border: 0; background: none; color: var(--mut); font-weight: 700; font-size: 13px; padding: 6px 10px; border-radius: 999px; cursor: pointer; min-height: 32px; }
.lp-lang button[aria-pressed="true"] { background: var(--lp-em-btn); color: #fff; }

.lp-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; border-radius: 12px; padding: 12px 22px; font-weight: 800; font-size: 15px; text-decoration: none; border: 1px solid transparent; cursor: pointer; min-height: 46px; transition: transform .15s ease, box-shadow .15s ease; }
.lp-btn-primary { background: linear-gradient(135deg, #168A54, #0F6B41); color: #fff; box-shadow: 0 8px 22px rgba(18, 122, 74, .28); }
.lp-btn-primary:hover { transform: translateY(-1px); }
.lp-btn-primary:disabled { opacity: .7; cursor: wait; }
.lp-btn-ghost { background: var(--panel); color: var(--tx); border-color: var(--line2); }
.lp-btn-sm { padding: 8px 14px; min-height: 38px; font-size: 14px; }
.lp-btn-block { width: 100%; margin-top: 6px; }

.lp-hero { position: relative; padding: 40px 0 56px; background:
    radial-gradient(800px 380px at 10% -10%, color-mix(in srgb, #1FA463 18%, transparent), transparent 70%),
    radial-gradient(700px 360px at 100% 0%, color-mix(in srgb, #F26A1B 14%, transparent), transparent 70%),
    linear-gradient(180deg, var(--lp-warm), var(--bg)); }
.lp-hero-grid { display: grid; gap: 32px; align-items: center; }
@media (min-width: 960px) { .lp-hero { padding: 72px 0 88px; } .lp-hero-grid { grid-template-columns: 1.15fr .85fr; gap: 56px; } }
.lp-eyebrow { display: inline-block; color: var(--lp-or); background: var(--goldSoft); font-weight: 800; font-size: 13px; padding: 4px 12px; border-radius: 999px; margin: 0 0 14px; }
.lp h1 { font-family: var(--font-display); font-size: clamp(28px, 6vw, 50px); line-height: 1.18; margin: 0 0 16px; letter-spacing: -.01em; color: var(--tx); }
.lp-lead { font-size: clamp(15px, 2.2vw, 18px); color: var(--mut); margin: 0 0 24px; max-width: 60ch; }
.lp-cta { display: flex; flex-wrap: wrap; gap: 12px; margin-bottom: 22px; }
.lp-points { list-style: none; padding: 0; margin: 0; display: flex; flex-wrap: wrap; gap: 10px 20px; }
.lp-points li { display: flex; align-items: center; gap: 6px; font-weight: 700; font-size: 14px; }
.lp-points svg, .lp-admin svg, .lp-eye svg, .lp-ico svg, .lp-trust-ico { width: 18px; height: 18px; fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
.lp-points svg { color: var(--lp-em); }
.lp-illus { display: block; width: 100%; max-width: 320px; margin-top: 28px; color: var(--lp-em); }

.lp-card { background: var(--panel); border: 1px solid var(--line); border-radius: 22px; padding: 24px 20px; box-shadow: var(--sh-md); position: relative; }
.lp-card::before { content: ""; position: absolute; inset: 0 0 auto 0; height: 4px; border-radius: 22px 22px 0 0; background: linear-gradient(90deg, #1FA463, #F26A1B); }
@media (min-width: 480px) { .lp-card { padding: 30px 28px; } }
.lp-card h2 { font-family: var(--font-display); font-size: 21px; margin: 0 0 4px; }
.lp-muted { color: var(--mut); margin: 0 0 18px; font-size: 14px; }
.lp-card label { display: block; font-weight: 700; font-size: 13.5px; margin: 0 0 6px; }
.lp-card input:not([type="checkbox"]) { width: 100%; box-sizing: border-box; min-height: 46px; padding: 10px 14px; border-radius: 12px; border: 1px solid var(--line2); background: var(--panel2); color: var(--tx); font-size: 16px; margin-bottom: 14px; }
.lp-card input:focus { border-color: var(--lp-em); outline: 3px solid color-mix(in srgb, #1FA463 35%, transparent); outline-offset: 0; }
.lp-pw { position: relative; }
.lp-pw input { padding-right: 50px !important; }
.lp-eye { position: absolute; right: 4px; top: 4px; width: 40px; height: 38px; border: 0; background: none; color: var(--mut); cursor: pointer; border-radius: 10px; display: grid; place-items: center; }
.lp-eye svg { width: 20px; height: 20px; }
.lp-error { color: var(--rose); font-size: 13px; font-weight: 600; margin: -6px 0 12px; }
.lp-alert { background: var(--roseSoft); color: var(--rose); border: 1px solid var(--rose); border-radius: 12px; padding: 10px 12px; font-size: 13px; font-weight: 600; margin-bottom: 14px; }
.lp-card .lp-remember { display: flex; align-items: center; gap: 8px; font-weight: 600; margin: 0 0 14px; cursor: pointer; }
.lp-remember input { width: 18px; height: 18px; accent-color: var(--lp-em-btn); }
.lp-small { font-size: 13px; color: var(--mut); margin: 16px 0 8px; text-align: center; }
.lp-admin { display: flex; align-items: center; justify-content: center; gap: 6px; font-size: 13px; color: var(--mut); text-decoration: underline; }

.lp-section { padding: 56px 0; }
@media (min-width: 960px) { .lp-section { padding: 80px 0; } }
.lp-h2 { font-family: var(--font-display); font-size: clamp(24px, 4vw, 34px); text-align: center; margin: 0 0 8px; }
.lp-left { text-align: left; }
.lp-center { text-align: center; margin-bottom: 32px; }
.lp-grid { list-style: none; padding: 0; margin: 0; display: grid; gap: 14px; grid-template-columns: 1fr; }
@media (min-width: 560px) { .lp-grid { grid-template-columns: repeat(2, 1fr); } }
@media (min-width: 900px) { .lp-grid { grid-template-columns: repeat(3, 1fr); gap: 18px; } }
@media (min-width: 1200px) { .lp-grid { grid-template-columns: repeat(4, 1fr); } }
.lp-feature { background: var(--panel); border: 1px solid var(--line); border-radius: 18px; padding: 20px; transition: transform .2s ease, box-shadow .2s ease; }
.lp-feature:hover { transform: translateY(-2px); box-shadow: var(--sh); }
.lp-feature h3 { font-size: 16px; margin: 12px 0 4px; }
.lp-feature p { margin: 0; color: var(--mut); font-size: 14px; }
.lp-ico { display: inline-grid; place-items: center; width: 44px; height: 44px; border-radius: 12px; background: var(--greenSoft); color: var(--lp-em); }
.lp-ico svg { width: 22px; height: 22px; }
.lp-ico-alt { background: var(--goldSoft); color: var(--lp-or); }

.lp-how { background: linear-gradient(180deg, var(--lp-warm), var(--lp-warm2)); }
.lp-steps { list-style: none; padding: 0; margin: 32px 0 0; display: grid; gap: 16px; }
@media (min-width: 768px) { .lp-steps { grid-template-columns: repeat(3, 1fr); gap: 24px; } }
.lp-steps li { background: var(--panel); border-radius: 18px; padding: 22px; border: 1px solid var(--line); }
.lp-steps h3 { margin: 10px 0 4px; font-size: 17px; }
.lp-steps p { margin: 0; color: var(--mut); font-size: 14px; }
.lp-num { display: inline-grid; place-items: center; width: 36px; height: 36px; border-radius: 50%; background: linear-gradient(135deg, #168A54, #0F6B41); color: #fff; font-weight: 800; }

.lp-trust { display: flex; gap: 20px; align-items: flex-start; max-width: 820px; }
.lp-trust-ico { width: 56px; height: 56px; flex-shrink: 0; color: var(--lp-em); stroke-width: 1.6; }
.lp-trust ul { margin: 12px 0 0; padding-left: 20px; color: var(--mut); }
.lp-trust li { margin-bottom: 8px; }
@media (max-width: 560px) { .lp-trust { flex-direction: column; } }

.lp-foot { border-top: 1px solid var(--line); padding: 24px 0; color: var(--mut); font-size: 13.5px; }
.lp-foot-in { display: flex; flex-wrap: wrap; gap: 10px 24px; align-items: center; justify-content: space-between; }
.lp-foot strong { color: var(--tx); font-size: 14px; }

@media (prefers-reduced-motion: reduce) {
    .lp *, .lp *::before { transition: none !important; animation: none !important; }
    .lp-btn-primary:hover, .lp-feature:hover { transform: none; }
}
</style>
