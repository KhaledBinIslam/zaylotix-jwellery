<?php

namespace App\Support\Parties;

/**
 * Bangladesh phone-number handling for parties. Accepts 01XXXXXXXXX, +8801XXXXXXXXX and 8801XXXXXXXXX (spaces, dashes,
 * dots and brackets allowed, Bangla digits allowed) and reduces all spellings to one comparison key.
 */
final class PhoneNumber
{
    private const BN = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    /** Bangla digits to ASCII; everything else unchanged. */
    public static function ascii(string $text): string
    {
        return strtr($text, self::BN);
    }

    /** Is this a Bangladesh mobile number in one of the accepted spellings? */
    public static function isValid(string $phone): bool
    {
        $compact = preg_replace('/[\s\-().]/u', '', self::ascii($phone)) ?? '';

        return preg_match('/^(?:\+?880|0)1[3-9]\d{8}$/', $compact) === 1;
    }

    /** Digits only; a +880/880 mobile number is folded to its local 01… form. Null when there are no digits. */
    public static function digits(?string $phone): ?string
    {
        if ($phone === null) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', self::ascii($phone)) ?? '';
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '8801')) {
            $digits = '0'.substr($digits, 3);
        }

        return substr($digits, 0, 20);
    }

    /** For search: the digits of a query that LOOKS like (part of) a phone number, else null. */
    public static function searchDigits(string $query): ?string
    {
        $ascii = self::ascii(trim($query));
        if ($ascii === '' || preg_match('/^[\d\s\-+().]+$/', $ascii) !== 1) {
            return null;
        }

        return self::digits($ascii);
    }
}
