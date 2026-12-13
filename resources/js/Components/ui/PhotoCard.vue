<script setup>
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from '@/composables/useI18n';

/**
 * The product's picture with "add / change / remove". The picture is shrunk in the browser before sending (phone photos
 * are large and shop internet is slow); the server re-encodes it again and never trusts what was sent.
 */
const props = defineProps({ photo: { type: String, default: null }, alt: { type: String, default: '' }, action: String, remove: String, canEdit: Boolean });
const { t } = useI18n();
const busy = ref(false);
const error = ref('');

async function shrink(file) {
    try {
        const image = await createImageBitmap(file);
        const k = Math.min(1, 1200 / Math.max(image.width, image.height));
        const canvas = document.createElement('canvas');
        canvas.width = Math.round(image.width * k);
        canvas.height = Math.round(image.height * k);
        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(image, 0, 0, canvas.width, canvas.height);
        const blob = await new Promise((done) => canvas.toBlob(done, 'image/jpeg', 0.85));
        return blob ? new File([blob], 'photo.jpg', { type: 'image/jpeg' }) : file;
    } catch {
        return file; // an old browser: send it as it is, the server checks and resizes it
    }
}

async function pick(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    error.value = '';
    busy.value = true;
    router.post(props.action, { photo: await shrink(file) }, {
        forceFormData: true,
        preserveScroll: true,
        onError: (e) => { error.value = e.photo || t('photo.failed'); },
        onFinish: () => { busy.value = false; },
    });
}

function drop() {
    if (window.confirm(t('photo.confirmRemove'))) router.delete(props.remove, { preserveScroll: true });
}
</script>

<template>
    <div v-if="photo || canEdit" class="zj-card photo-card">
        <img v-if="photo" :src="photo" :alt="alt">
        <div v-else class="zj-muted">{{ t('photo.none') }}</div>
        <div v-if="canEdit" class="photo-actions">
            <label class="zj-btn zj-btn--sm">
                {{ busy ? t('photo.sending') : photo ? t('photo.change') : t('photo.add') }}
                <input type="file" accept="image/jpeg,image/png,image/webp" :disabled="busy" hidden @change="pick">
            </label>
            <button v-if="photo" type="button" class="zj-btn zj-btn--sm" :disabled="busy" @click="drop">{{ t('photo.remove') }}</button>
        </div>
        <p v-if="error" class="zj-err" role="alert">{{ error }}</p>
    </div>
</template>

<style scoped>
.photo-card { display: flex; flex-direction: column; align-items: center; gap: 10px; padding: 12px; margin-bottom: 14px; }
.photo-card img { max-width: 100%; max-height: 320px; border-radius: 10px; object-fit: contain; }
.photo-actions { display: flex; gap: 8px; }
</style>
