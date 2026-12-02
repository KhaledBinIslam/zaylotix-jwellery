// Small helpers for the customer / supplier screens. Strings only — nothing here turns text into a number.
import { fromBnDigits } from '@/support/format';

/** What a person types into a phone box: Bangla → ASCII digits; keep digits, + and the usual separators. */
export function cleanPhoneInput(raw) {
    return fromBnDigits(raw).replace(/[^0-9+\-\s().]/g, '');
}

/** A tel: link target — digits and a leading + only. */
export function telHref(phone) {
    const compact = fromBnDigits(String(phone || '')).replace(/[^0-9+]/g, '');
    return compact ? `tel:${compact}` : null;
}
