// Calendar-date helpers for the admin console (subscription start/expiry). Dates travel as plain 'YYYY-MM-DD'
// strings — no time, no timezone — so arithmetic is done on the calendar fields, never on epoch milliseconds
// of a local midnight (which shifts across DST) and never via toISOString() (which is the UTC date: for a
// browser in Dhaka, UTC+6, that is YESTERDAY's date between 00:00 and 06:00).

const pad = (n) => String(n).padStart(2, '0');

/** Today's date in the browser's own timezone. */
export function todayLocal(now = new Date()) {
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
}

function parse(iso) {
    const m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(iso || ''));
    if (!m) throw new RangeError(`Not a YYYY-MM-DD date: ${iso}`);
    return { y: Number(m[1]), m: Number(m[2]), d: Number(m[3]) };
}

export function addDaysIso(iso, days) {
    const { y, m, d } = parse(iso);
    const t = new Date(Date.UTC(y, m - 1, d + days));
    return `${String(t.getUTCFullYear()).padStart(4, '0')}-${pad(t.getUTCMonth() + 1)}-${pad(t.getUTCDate())}`;
}

/** Adds calendar months, clamping to the last day of a shorter month (31 Jan + 1 month = 28/29 Feb). */
export function addMonthsIso(iso, months) {
    const { y, m, d } = parse(iso);
    const total = y * 12 + (m - 1) + months;
    const ny = Math.floor(total / 12);
    const nm = ((total % 12) + 12) % 12; // 0-based
    const lastDay = new Date(Date.UTC(ny, nm + 1, 0)).getUTCDate();
    return `${String(ny).padStart(4, '0')}-${pad(nm + 1)}-${pad(Math.min(d, lastDay))}`;
}

/** Whether `iso` is strictly before today (a subscription ending today is still valid today). */
export function isPast(iso, today = todayLocal()) {
    return Boolean(iso) && String(iso) < today; // ISO dates sort lexicographically
}
