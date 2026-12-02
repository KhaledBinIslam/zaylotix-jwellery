// Minimal in-house i18n: a flat key -> { bn, en } dictionary plus t(key) (see composables/useI18n.js).
// Bangla (bn) is the default language; English (en) is always available.
//
// The catalogue is assembled from resources/js/lang/*.js — one small file per area (common, shell, auth,
// staff, settings, rates, calculator …). A feature module adds its own file; nothing here needs editing.
// A key missing from the active language falls back to Bangla; a key missing everywhere renders as the
// key itself so the gap is visible during development rather than silently blank.
const modules = import.meta.glob('./lang/*.js', { eager: true });

export const translations = {};
for (const [path, mod] of Object.entries(modules)) {
    for (const [key, entry] of Object.entries(mod.default || {})) {
        if (translations[key] && import.meta.env?.DEV) {
            console.warn(`i18n: duplicate key "${key}" (also defined in ${path})`);
        }
        translations[key] = entry;
    }
}
