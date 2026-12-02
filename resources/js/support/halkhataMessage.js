// Halkhata message text and wa.me links, built in the browser exactly as the server builds them
// (App\Support\Halkhata\Halkhata::render() / ::waLink()), so the link the user clicks carries the same text the
// server records. Checked against real server output by __tests__/appHalkhataFromControllerProps.test.js.

/** One pass over {name} {due} {shop}, like PHP strtr(): a value that itself contains "{due}" is never expanded again. */
export function renderMessage(template, { name, due, shop }) {
    const values = { name: name ?? '', due: due ?? '', shop: shop ?? '' };
    return String(template ?? '').replace(/\{(name|due|shop)\}/g, (_, k) => values[k]);
}

/** PHP rawurlencode(): encodeURIComponent plus ! ' ( ) * */
export function rawUrlEncode(text) {
    return encodeURIComponent(text).replace(/[!'()*]/g, (c) => `%${c.charCodeAt(0).toString(16).toUpperCase()}`);
}

/** Click-to-chat link for an already-normalised 8801… number; null when the customer has no valid number. */
export function waLink(waPhone, text) {
    return waPhone ? `https://wa.me/${waPhone}?text=${rawUrlEncode(text)}` : null;
}
