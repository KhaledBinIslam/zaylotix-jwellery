<script setup>
/** Small square product picture; a quiet placeholder when there is none. */
defineProps({ src: { type: String, default: null }, alt: { type: String, default: '' }, size: { type: Number, default: 56 } });
</script>

<template>
    <span class="thumb" :style="{ width: `${size}px`, height: `${size}px` }">
        <img v-if="src" :src="src" :alt="alt" loading="lazy" decoding="async">
        <svg v-else viewBox="0 0 24 24" aria-hidden="true"><path d="M6 3h12l3 6-9 12L3 9z M3 9h18" /></svg>
    </span>
</template>

<style scoped>
.thumb { display: inline-flex; flex: 0 0 auto; align-items: center; justify-content: center; overflow: hidden; border-radius: 10px; border: 1px solid var(--line); background: #fff; vertical-align: middle; }
.thumb img { width: 100%; height: 100%; object-fit: cover; }
.thumb svg { width: 45%; height: 45%; fill: none; stroke: var(--mut); stroke-width: 1.4; stroke-linejoin: round; }
</style>
