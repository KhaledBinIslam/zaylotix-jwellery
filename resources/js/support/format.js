// Display formatting for money and weights.
//
// HARD RULE: every figure arrives from the server as an exact decimal STRING and is formatted by string
// manipulation only. Nothing here ever calls parseFloat/Number on a price or a weight — a float would
// reintroduce exactly the rounding drift the server-side Decimal arithmetic exists to prevent.

const BN_DIGITS = ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'];

/** "1,234.50" → "১,২৩৪.৫০" */
export function toBnDigits(text) {
    return String(text).replace(/[0-9]/g, (d) => BN_DIGITS[Number(d)]);
}

/** "১২.৫" → "12.5": people type Bangla digits; the server only ever sees ASCII. */
export function fromBnDigits(text) {
    return String(text).replace(/[০-৯]/g, (d) => String(BN_DIGITS.indexOf(d)));
}

/**
 * Clean what a person typed into a number field: Bangla → ASCII digits, drop everything except digits and a
 * single decimal point. Returns a STRING (never a number) so no precision is ever lost.
 */
export function cleanNumberInput(raw) {
    const ascii = fromBnDigits(raw).replace(/[^0-9.]/g, '');
    const firstDot = ascii.indexOf('.');

    return firstDot === -1 ? ascii : ascii.slice(0, firstDot + 1) + ascii.slice(firstDot + 1).replace(/\./g, '');
}

/** Bangladeshi digit grouping: 1234567 → 12,34,567 (three, then twos). */
export function groupLakh(integerDigits) {
    const s = String(integerDigits).replace(/^0+(?=\d)/, '');
    if (s.length <= 3) return s;
    const last3 = s.slice(-3);
    const rest = s.slice(0, -3).replace(/\B(?=(\d{2})+(?!\d))/g, ',');
    return `${rest},${last3}`;
}

/**
 * @param {string|null|undefined} value exact decimal string from the server (already rounded to `scale`)
 * @param {{scale?: number, lang?: 'bn'|'en', symbol?: boolean}} opts
 */
export function formatMoney(value, { scale = 2, lang = 'bn', symbol = true } = {}) {
    if (value === null || value === undefined || value === '') return '—';

    let s = String(value);
    const negative = s.startsWith('-');
    if (negative) s = s.slice(1);

    const [intPart, fracPart = ''] = s.split('.');
    const frac = scale > 0 ? (fracPart + '0'.repeat(scale)).slice(0, scale) : '';
    let out = groupLakh(intPart || '0') + (frac ? `.${frac}` : '');
    if (symbol) out = `৳${out}`;
    if (negative && /[1-9]/.test(out)) out = `−${out}`;

    return lang === 'bn' ? toBnDigits(out) : out;
}

/** Grams, trailing zeros trimmed, e.g. "26.00100" → "26.001 g". */
export function formatGrams(value, { lang = 'bn' } = {}) {
    if (value === null || value === undefined || value === '') return '—';
    let s = String(value);
    if (s.includes('.')) s = s.replace(/0+$/, '').replace(/\.$/, '');
    const out = `${s} ${lang === 'bn' ? 'গ্রাম' : 'g'}`;

    return lang === 'bn' ? toBnDigits(out) : out;
}

/** A plain number-like string in the active language's digits (no grouping, no symbol). */
export function formatPlain(value, { lang = 'bn' } = {}) {
    if (value === null || value === undefined || value === '') return '—';

    return lang === 'bn' ? toBnDigits(value) : String(value);
}
