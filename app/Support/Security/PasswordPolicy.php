<?php

namespace App\Support\Security;

/**
 * Minimum bar for privileged accounts (platform administrators, and later shop
 * owners). Applies in EVERY environment — the product this was copied from
 * shipped a seeded admin with the password "password" and only enforced a
 * strength check in production, which is exactly how default credentials reach
 * a real deployment.
 *
 * Returns human-readable violations rather than a bool so callers (CLI, forms,
 * tests) can show the user precisely what to fix.
 */
final class PasswordPolicy
{
    public const MIN_LENGTH = 12;

    /** Lower-cased; matched exactly and as a substring of the password. */
    private const COMMON = [
        'password', 'passw0rd', 'qwerty', 'qwertyuiop', 'letmein', 'welcome', 'admin', 'administrator',
        'changeme', 'iloveyou', '123456', '12345678', '123456789', '1234567890', '111111', '000000',
        'abc123', 'zaylotix', 'jewellery', 'jewelry', 'byapari',
    ];

    /**
     * @param  array<int,string>  $personalTerms  e.g. the user's email local-part or name; the password may not contain them
     * @return list<string> empty when acceptable
     */
    public static function violations(string $password, array $personalTerms = []): array
    {
        $violations = [];

        if (mb_strlen($password) < self::MIN_LENGTH) {
            $violations[] = 'must be at least '.self::MIN_LENGTH.' characters long';
        }

        $classes = (int) preg_match('/[a-z]/', $password)
            + (int) preg_match('/[A-Z]/', $password)
            + (int) preg_match('/\d/', $password)
            + (int) preg_match('/[^a-zA-Z\d]/', $password);
        if ($classes < 3) {
            $violations[] = 'must mix at least three of: lower-case, upper-case, digits, symbols';
        }

        $lower = mb_strtolower($password);
        foreach (self::COMMON as $weak) {
            if (str_contains($lower, $weak)) {
                $violations[] = "must not contain a common/guessable word ('{$weak}')";
                break;
            }
        }

        foreach ($personalTerms as $term) {
            $term = mb_strtolower(trim($term));
            if (mb_strlen($term) >= 3 && str_contains($lower, $term)) {
                $violations[] = 'must not contain your name or email';
                break;
            }
        }

        if (preg_match('/(.)\1{3,}/u', $password) === 1) {
            $violations[] = 'must not repeat the same character four or more times in a row';
        }

        return $violations;
    }

    public static function passes(string $password, array $personalTerms = []): bool
    {
        return self::violations($password, $personalTerms) === [];
    }
}
