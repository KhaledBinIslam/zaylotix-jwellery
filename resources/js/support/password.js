// Generates the first password an administrator hands to a new business owner. Uses the browser's CSPRNG
// (never Math.random), draws without modulo bias, and avoids look-alike characters (0/O, 1/l/I) because the
// administrator usually has to read it out over the phone.
//
// It must satisfy app/Support/Security/PasswordPolicy.php: at least 12 characters, at least three character
// classes, and no common words. The generator guarantees all four classes and a 16-character default length;
// the server still validates, so a policy change can never be bypassed from the browser.

const LOWER = 'abcdefghijkmnpqrstuvwxyz';
const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
const DIGITS = '23456789';
const SYMBOLS = '!@#$%&*?-_';
const ALL = LOWER + UPPER + DIGITS + SYMBOLS;

function randomBelow(n, rng) {
    // rejection sampling: discard values from the incomplete last bucket so every index is equally likely
    const limit = Math.floor(0x100000000 / n) * n;
    const buf = new Uint32Array(1);
    for (;;) {
        rng(buf);
        if (buf[0] < limit) return buf[0] % n;
    }
}

const secureRandom = (buf) => globalThis.crypto.getRandomValues(buf);

/** @param {number} length  at least 12 @param {(buf: Uint32Array) => void} rng  injectable for tests */
export function generatePassword(length = 16, rng = secureRandom) {
    if (!Number.isInteger(length) || length < 12) throw new RangeError('A generated password must be at least 12 characters.');

    const chars = [LOWER, UPPER, DIGITS, SYMBOLS].map((set) => set[randomBelow(set.length, rng)]);
    while (chars.length < length) chars.push(ALL[randomBelow(ALL.length, rng)]);

    // Fisher–Yates, so the guaranteed characters are not always the first four
    for (let i = chars.length - 1; i > 0; i--) {
        const j = randomBelow(i + 1, rng);
        [chars[i], chars[j]] = [chars[j], chars[i]];
    }
    return chars.join('');
}
