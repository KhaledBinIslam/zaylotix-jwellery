import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import { fileURLToPath, URL } from 'node:url';

// Separate from vite.config.js on purpose — that one carries the Laravel
// dev-server plugin, which Vitest doesn't need and shouldn't try to boot.
// The Vue plugin is here so the page-render smoke tests can import real .vue files.
export default defineConfig({
    // same template options as vite.config.js: absolute URLs such as /icons/… are public files, not imports
    plugins: [vue({ template: { transformAssetUrls: { base: null, includeAbsolute: false } } })],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js', import.meta.url)),
        },
    },
    test: {
        environment: 'node',
        include: ['resources/js/**/__tests__/**/*.test.js'],
    },
});
