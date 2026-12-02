// The public home page is client-facing: it must not claim what the product does not do or cannot prove.
import { describe, expect, it } from 'vitest';
import landing from '../lang/landing.js';

const FORBIDDEN = ['offline', 'অফলাইন', '#1', 'best', 'সেরা', 'guarantee', 'নিশ্চিত', 'certified', 'ISO', 'NBR'];

describe('landing page copy', () => {
    it('contains none of the forbidden claim words', () => {
        const hits = [];
        for (const [key, entry] of Object.entries(landing)) {
            for (const lang of ['bn', 'en']) {
                const text = entry[lang];
                for (const word of FORBIDDEN) {
                    const re = /^[A-Za-z]+$/.test(word) ? new RegExp(`\\b${word}`, word === 'ISO' || word === 'NBR' ? '' : 'i') : null;
                    if (re ? re.test(text) : text.includes(word)) hits.push(`${key}.${lang}: ${word}`);
                }
            }
        }
        expect(hits).toEqual([]);
    });

    it('has no phone numbers, emails or prices', () => {
        const all = Object.values(landing).flatMap((e) => [e.bn, e.en]).join('\n');
        expect(all).not.toMatch(/@[a-z0-9-]+\./i);
        expect(all).not.toMatch(/(\+?88)?01[3-9]\d{8}|[০-৯]{6,}/);
        expect(all).not.toMatch(/৳|\bTk\b|BDT|whatsapp/i);
    });
});
