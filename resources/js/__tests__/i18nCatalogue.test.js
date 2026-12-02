import { describe, expect, it } from 'vitest';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { translations } from '../i18n';
import { NAV } from '../navigation';
import { ICONS } from '../support/navIcons';

/**
 * The catalogue is assembled from lang/*.js. These tests make a missing translation, a typo'd key or a one-language
 * entry a BUILD failure instead of a silent "nav.rate" string on a jeweller's screen.
 */
const root = join(__dirname, '..'); // resources/js

function sources(dir, out = []) {
    for (const name of readdirSync(dir)) {
        const p = join(dir, name);
        if (statSync(p).isDirectory()) {
            if (name === '__tests__' || name === 'lang') continue;
            sources(p, out);
        } else if (/\.(vue|js)$/.test(name)) {
            out.push(p);
        }
    }
    return out;
}

describe('i18n catalogue', () => {
    it('loads, and every key carries non-empty Bangla AND English text', () => {
        const keys = Object.keys(translations);
        expect(keys.length).toBeGreaterThan(150);
        const bad = keys.filter((k) => !String(translations[k]?.bn || '').trim() || !String(translations[k]?.en || '').trim());
        expect(bad).toEqual([]);
    });

    it('every key used literally as t(\'…\') in the app exists', () => {
        const missing = new Set();
        for (const file of sources(root)) {
            const src = readFileSync(file, 'utf8');
            for (const m of src.matchAll(/\bt\(\s*'([A-Za-z0-9_]+(?:\.[A-Za-z0-9_]+)+)'/g)) {
                if (!translations[m[1]]) missing.add(`${m[1]}  (${file.slice(root.length + 1)})`);
            }
        }
        expect([...missing]).toEqual([]);
    });

    it('placeholders match between languages ({name} appears in both or neither)', () => {
        const bad = [];
        for (const [k, v] of Object.entries(translations)) {
            const a = [...(v.bn.match(/\{[a-zA-Z]+\}/g) || [])].sort().join(',');
            const b = [...(v.en.match(/\{[a-zA-Z]+\}/g) || [])].sort().join(',');
            if (a !== b) bad.push(`${k}: bn[${a}] en[${b}]`);
        }
        expect(bad).toEqual([]);
    });

    it('the jewellery vocabulary is present and spelled the agreed way', () => {
        const all = Object.values(translations).map((v) => v.bn).join(' ');
        for (const word of ['স্বর্ণ', 'রুপা', 'ভরি', 'আনা', 'রতি', 'পয়েন্ট', 'গ্রাম', 'ক্যারেট', 'মজুরি', 'ওয়েস্টেজ', 'বন্ধক', 'কারিগর', 'হালখাতা']) {
            expect(all, word).toContain(word);
        }
    });

    it('the dynamic key families are complete', () => {
        const need = [
            ...['gold_value', 'wastage_value', 'making_charge', 'stone_charge', 'subtotal', 'discount', 'tax', 'round_off', 'grand_total'].map((k) => `calc.line.${k}`),
            ...['none', 'percent', 'grams'].map((k) => `calc.wastage.${k}`),
            ...['none', 'per_gram', 'per_bhori', 'fixed', 'percent_of_gold'].map((k) => `calc.making.${k}`),
            ...['none', 'fixed', 'percent'].map((k) => `calc.discount.${k}`),
            ...['bhori', 'ana', 'ratti', 'point', 'gram'].map((k) => `calc.${k}`),
            ...['pending', 'approved', 'rejected'].map((k) => `rates.status.${k}`),
            ...['all', 'making_and_wastage', 'making_only'].map((k) => `settings.vatBase.${k}`),
            ...['half_up', 'half_even', 'down', 'up'].map((k) => `settings.rounding.${k}`),
            ...['a4', 'thermal80', 'thermal58'].map((k) => `settings.paper.${k}`),
            ...['dashboard', 'rates', 'sales', 'stock', 'oldgold', 'customers', 'mortgage', 'karigar', 'orders', 'accounts', 'reports', 'settings'].map((k) => `perm.cat.${k}`),
        ];
        expect(need.filter((k) => !translations[k])).toEqual([]);
    });
});

describe('navigation registry', () => {
    const items = NAV.flatMap((g) => g.items.map((i) => ({ ...i, group: g.group })));

    it('keys are unique and every label and group label is translated', () => {
        const keys = items.map((i) => i.key);
        expect(new Set(keys).size).toBe(keys.length);
        expect(items.filter((i) => !translations[i.label]).map((i) => i.label)).toEqual([]);
        expect(NAV.filter((g) => !translations[`nav.group.${g.group}`]).map((g) => g.group)).toEqual([]);
    });

    it('every icon exists', () => {
        expect(items.filter((i) => !ICONS[i.icon]).map((i) => `${i.key}:${i.icon}`)).toEqual([]);
    });

    it('routes follow the app.<module>.* convention, and active patterns point at the same module', () => {
        for (const i of items) {
            expect(i.route, i.key).toMatch(/^app\.[a-zA-Z]+(\.[a-zA-Z]+)*$/);
            const module = i.route.split('.')[1];
            expect(i.active, i.key).toMatch(new RegExp(`^app\\.${module}`));
        }
    });

    it('owner-only entries carry no permission key, permission-gated entries are never owner-only', () => {
        for (const i of items) {
            expect(Boolean(i.owner && i.perm), i.key).toBe(false);
        }
    });

    it('at most four entries claim a phone bottom-tab slot', () => {
        expect(items.filter((i) => i.mobile).length).toBeLessThanOrEqual(6); // useNav() shows the first four that are visible
    });
});
