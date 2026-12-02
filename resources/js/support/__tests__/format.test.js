import { describe, expect, it } from 'vitest';
import { cleanNumberInput, formatGrams, formatMoney, formatPlain, fromBnDigits, groupLakh, toBnDigits } from '../format';

describe('Bangladeshi digit grouping (lakh / crore)', () => {
    it('groups three, then twos', () => {
        expect(groupLakh('0')).toBe('0');
        expect(groupLakh('999')).toBe('999');
        expect(groupLakh('1000')).toBe('1,000');
        expect(groupLakh('118000')).toBe('1,18,000');
        expect(groupLakh('1234567')).toBe('12,34,567');
        expect(groupLakh('123456789')).toBe('12,34,56,789');
        expect(groupLakh('0001000')).toBe('1,000');
    });
});

describe('formatMoney — exact strings in, exact strings out', () => {
    it('English digits', () => {
        expect(formatMoney('129800', { lang: 'en' })).toBe('৳1,29,800.00');
        expect(formatMoney('11800.3', { lang: 'en' })).toBe('৳11,800.30');
        expect(formatMoney('0.5', { lang: 'en', scale: 2 })).toBe('৳0.50');
        expect(formatMoney('118000', { lang: 'en', scale: 0 })).toBe('৳1,18,000');
        expect(formatMoney('118000', { lang: 'en', symbol: false })).toBe('1,18,000.00');
    });

    it('Bangla digits', () => {
        expect(formatMoney('129800', { lang: 'bn' })).toBe('৳১,২৯,৮০০.০০');
        expect(formatMoney('294482.27', { lang: 'bn' })).toBe('৳২,৯৪,৪৮২.২৭');
    });

    it('negatives use a real minus sign, and zero is never shown negative', () => {
        expect(formatMoney('-3.3', { lang: 'en' })).toBe('−৳3.30');
        expect(formatMoney('-0', { lang: 'en' })).toBe('৳0.00');
        expect(formatMoney('-0.00', { lang: 'en' })).toBe('৳0.00');
    });

    it('does not lose precision on values a float cannot represent', () => {
        // 17+ significant digits: a Number() round trip would corrupt these
        // last three digits "567", the other fourteen in pairs from the right: 12,34,56,78,90,12,34
        expect(formatMoney('12345678901234567.89', { lang: 'en', symbol: false })).toBe('12,34,56,78,90,12,34,567.89');
        expect(formatMoney('0.30000000000000004', { lang: 'en', scale: 2, symbol: false })).toBe('0.30');
    });

    it('empty values show a dash, never "NaN" or "undefined"', () => {
        for (const v of [null, undefined, '']) expect(formatMoney(v)).toBe('—');
    });
});

describe('weights and digits', () => {
    it('formats grams with trailing zeros trimmed', () => {
        expect(formatGrams('26.00100', { lang: 'en' })).toBe('26.001 g');
        expect(formatGrams('11.664', { lang: 'bn' })).toBe('১১.৬৬৪ গ্রাম');
        expect(formatGrams('10', { lang: 'en' })).toBe('10 g');
        expect(formatGrams('0.50', { lang: 'en' })).toBe('0.5 g');
    });

    it('converts digits both ways', () => {
        expect(toBnDigits('1,29,800.50')).toBe('১,২৯,৮০০.৫০');
        expect(fromBnDigits('১২.৫')).toBe('12.5');
        expect(formatPlain('0.85', { lang: 'bn' })).toBe('০.৮৫');
    });
});

describe('cleanNumberInput — what people type into a number box', () => {
    it('accepts Bangla digits and keeps a single decimal point', () => {
        expect(cleanNumberInput('১২.৫')).toBe('12.5');
        expect(cleanNumberInput('11.664')).toBe('11.664');
        expect(cleanNumberInput('1.2.3')).toBe('1.23');
        expect(cleanNumberInput('1,18,000')).toBe('118000');
        expect(cleanNumberInput('৳ 500')).toBe('500');
        expect(cleanNumberInput('abc')).toBe('');
        expect(cleanNumberInput('-5')).toBe('5');
    });

    it('always returns a string, never a number', () => {
        expect(typeof cleanNumberInput('12')).toBe('string');
    });
});
