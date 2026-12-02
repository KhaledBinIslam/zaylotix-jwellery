<script setup>
// One labelled form control with its validation message. The control goes in the default slot; wrapping it in the
// <label> is what ties the two together for screen readers and makes a click on the label focus the control.
defineProps({
    label: { type: String, required: true },
    hint: { type: String, default: '' },
    error: { type: String, default: '' },
    required: { type: Boolean, default: false },
});
</script>

<template>
    <div>
        <label class="block">
            <span class="text-sm font-medium text-gray-600">
                {{ label }}<span v-if="required" class="text-rose-500" aria-hidden="true"> *</span>
                <span v-if="hint" class="text-xs font-normal text-gray-400"> — {{ hint }}</span>
            </span>
            <slot />
        </label>
        <div v-if="error" class="text-rose-600 text-xs mt-1" role="alert">{{ error }}</div>
    </div>
</template>
