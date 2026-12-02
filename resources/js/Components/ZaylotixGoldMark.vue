<script setup>
// Landing-page wordmark: a faceted gem outline in champagne gold + "Zaylotix" / "Jewellery ERP".
// Pure inline SVG + text (no image file), so it works under the CSP and needs no network request.
defineProps({
    size: { type: Number, default: 34 },
    sub: { type: String, default: 'Jewellery ERP' },
    showText: { type: Boolean, default: true },
});
</script>

<template>
    <span class="zgm">
        <svg :width="size" :height="size" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
            <g fill="none" stroke="#B8963A" stroke-width="1.75" stroke-linejoin="round" stroke-linecap="round">
                <path d="M9 5h14l6 7-13 16L3 12z" />
                <path d="M3 12h26M12 12l4 16 4-16M9 5l3 7 4-7 4 7 3-7" />
            </g>
        </svg>
        <span v-if="showText" class="zgm-text">
            <strong>Zaylotix</strong>
            <small>{{ sub }}</small>
        </span>
    </span>
</template>

<style scoped>
.zgm { display: inline-flex; align-items: center; gap: 10px; min-width: 0; }
.zgm svg { flex-shrink: 0; }
.zgm-text { display: flex; flex-direction: column; line-height: 1.1; min-width: 0; }
.zgm-text strong { color: #1F2328; font-size: 18px; font-weight: 800; letter-spacing: .01em; }
.zgm-text small { color: #7A6018; font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; }
</style>
