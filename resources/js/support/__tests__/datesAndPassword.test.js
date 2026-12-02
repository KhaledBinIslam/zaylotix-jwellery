import { describe, expect, it } from 'vitest';
import { addDaysIso, addMonthsIso, isPast, todayLocal } from '../dates';
import { generatePassword } from '../password';

describe('calendar dates', () => {
    it("todayLocal uses the browser's local calendar day, not the UTC day", () => {
        // 01:00 on 5 January in the machine's own timezone — whatever that timezone is, the answer is the 5th.
        expect(todayLocal(new Date(2026, 0, 5, 1, 0, 0))).toBe('2026-01-05');
        expect(todayLocal(new Date(2026, 11, 31, 23, 59, 59))).toBe('2026-12-31');
    });

    it('adds days across month and year ends and leap days', () => {
        expect(addDaysIso('2026-02-27', 7)).toBe('2026-03-06');
        expect(addDaysIso('2026-12-30', 3)).toBe('2027-01-02');
        expect(addDaysIso('2024-02-28', 1)).toBe('2024-02-29');
        expect(addDaysIso('2026-03-01', -1)).toBe('2026-02-28');
        expect(addDaysIso('2026-11-29', 0)).toBe('2026-11-29');
    });

    it('adds months, clamping to the end of a shorter month', () => {
        expect(addMonthsIso('2026-01-31', 1)).toBe('2026-02-28');
        expect(addMonthsIso('2024-01-31', 1)).toBe('2024-02-29');
        expect(addMonthsIso('2026-12-15', 1)).toBe('2027-01-15');
        expect(addMonthsIso('2026-03-31', -1)).toBe('2026-02-28');
        expect(addMonthsIso('2026-11-29', 12)).toBe('2027-11-29');
        expect(addMonthsIso('2026-01-15', -2)).toBe('2025-11-15');
        expect(addMonthsIso('2024-02-29', 12)).toBe('2025-02-28');
    });

    it('rejects anything that is not a plain calendar date', () => {
        expect(() => addDaysIso('29/11/2026', 1)).toThrow(RangeError);
        expect(() => addMonthsIso('', 1)).toThrow(RangeError);
        expect(() => addDaysIso(null, 1)).toThrow(RangeError);
    });

    it('a subscription that ends today is still valid today, one that ended yesterday is not', () => {
        expect(isPast('2026-11-29', '2026-11-29')).toBe(false);
        expect(isPast('2026-11-28', '2026-11-29')).toBe(true);
        expect(isPast('2026-12-01', '2026-11-29')).toBe(false);
        expect(isPast('', '2026-11-29')).toBe(false);
        expect(isPast(null, '2026-11-29')).toBe(false);
    });
});

describe('generated owner password', () => {
    const hasAll = (p) => /[a-z]/.test(p) && /[A-Z]/.test(p) && /\d/.test(p) && /[^a-zA-Z\d]/.test(p);

    it('is long enough, uses all four character classes and avoids look-alike characters', () => {
        for (let i = 0; i < 300; i++) {
            const p = generatePassword();
            expect(p).toHaveLength(16);
            expect(hasAll(p), p).toBe(true);
            expect(p, p).not.toMatch(/[0O1lI]/);
        }
    });

    it('honours a longer length and refuses a weak one', () => {
        expect(generatePassword(24)).toHaveLength(24);
        expect(() => generatePassword(8)).toThrow(RangeError);
        expect(() => generatePassword(12.5)).toThrow(RangeError);
    });

    it('never repeats (it is random, not derived from the shop)', () => {
        const seen = new Set();
        for (let i = 0; i < 500; i++) seen.add(generatePassword());
        expect(seen.size).toBe(500);
    });

    it('works with an injected random source and still meets the policy', () => {
        // A deterministic source (a Weyl sequence over 32 bits) — also proves the rejection sampling terminates
        // and the shuffle only ever indexes inside its range, whatever the source returns.
        let n = 1;
        const rng = (buf) => { buf[0] = Math.imul(n++, 2654435761) >>> 0; };
        const p = generatePassword(16, rng);
        expect(p).toHaveLength(16);
        expect(hasAll(p)).toBe(true);
        expect(p).toBe(generatePassword(16, (() => { let m = 1; return (buf) => { buf[0] = Math.imul(m++, 2654435761) >>> 0; }; })()));
    });
});
