// The public home page is client-facing: it must not claim what the product does not do or cannot prove.
// Unbuilt features may be named ONLY in the landing.notyet.* keys ("Not yet available / planned").
import { describe, expect, it } from 'vitest';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import landing from '../lang/landing.js';

const FORBIDDEN = ['offline', 'অফলাইন', '#1', 'best', 'সেরা', 'guarantee', 'নিশ্চিত', 'certified', 'certificate', 'সার্টিফাইড', 'ISO', 'NBR',
    'unlimited', 'আনলিমিটেড', 'সীমাহীন', 'uptime', 'testimonial', 'compliant', 'compliance'];
const ALLOWED_PHONE = '01979894356';
const ALLOWED_EMAIL = 'info@zaylotix.com';

const entries = Object.entries(landing);
const claimText = entries.filter(([k]) => !k.startsWith('landing.notyet.')).flatMap(([, e]) => [e.bn, e.en]).join('\n');
const allText = entries.flatMap(([, e]) => [e.bn, e.en]).join('\n');
const vueSource = readFileSync(join(__dirname, '..', 'Pages', 'App', 'Landing.vue'), 'utf8');

function hits(text) {
    return FORBIDDEN.filter((word) => {
        const re = /^[A-Za-z]+$/.test(word) ? new RegExp(`\\b${word}`, word === 'ISO' || word === 'NBR' ? '' : 'i') : null;
        return re ? re.test(text) : text.includes(word);
    });
}

describe('landing page copy', () => {
    it('contains none of the forbidden claim words outside the "not yet available" section', () => {
        expect(hits(claimText)).toEqual([]);
    });

    it('the "not yet available" section names offline use and live rates honestly', () => {
        const notyet = entries.filter(([k]) => k.startsWith('landing.notyet.')).map(([, e]) => e.en).join('\n');
        expect(notyet).toMatch(/offline/i);
        expect(notyet).toMatch(/live market rates/i);
        expect(notyet).toMatch(/purchase invoices/i);
    });

    it('has no prices, currency amounts or customer counts', () => {
        expect(allText).not.toMatch(/৳|\bTk\b|BDT|\$\s?\d|taka|টাকা\s*[০-৯\d]|[০-৯\d]\s*টাকা/i);
        expect(allText).not.toMatch(/\d[\d,]*\s*\+|[০-৯][০-৯,]*\s*\+|\d+\s*(shops|customers|clients|users)|[০-৯]+\s*(টি|জন)/i);
        expect(allText).not.toMatch(/pricing|দাম দেখুন|প্যাকেজ|per month|মাসিক/i);
    });

    it('carries only the company\'s own phone, WhatsApp and email', () => {
        for (const text of [allText, vueSource]) {
            const phones = [...text.matchAll(/(?:\+?88)?01[3-9]\d{8}|[০-৯]{6,}/g)].map((m) => m[0].replace(/^\+?88/, ''));
            expect(phones.filter((p) => p !== ALLOWED_PHONE)).toEqual([]);
            const emails = [...text.matchAll(/[a-z0-9._%+-]+@[a-z0-9-]+\.[a-z.]+/gi)].map((m) => m[0].toLowerCase());
            expect(emails.filter((e) => e !== ALLOWED_EMAIL)).toEqual([]);
            const wa = [...text.matchAll(/wa\.me\/(\d+)/g)].map((m) => m[1]);
            expect(wa.filter((n) => n !== `88${ALLOWED_PHONE}`)).toEqual([]);
        }
    });

    it('does not publish demo credentials', () => {
        expect(allText).not.toMatch(/password\s*[:=]|পাসওয়ার্ড\s*[:=]|demo@|demo123/i);
    });
});
