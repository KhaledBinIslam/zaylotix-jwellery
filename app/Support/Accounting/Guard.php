<?php

namespace App\Support\Accounting;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * @internal Small input checks shared by the value objects.
 */
final class Guard
{
    /** A positive integer id or a non-blank string id (strings are returned trimmed). */
    public static function identifier(int|string $id, string $what): int|string
    {
        if (is_int($id)) {
            if ($id < 1) {
                throw new InvalidArgumentException("{$what} must be a positive integer or a non-blank string, got {$id}.");
            }

            return $id;
        }

        $trimmed = trim($id);
        if ($trimmed === '') {
            throw new InvalidArgumentException("{$what} must not be blank.");
        }

        return $trimmed;
    }

    /** A non-blank, trimmed string of at most $maxLength characters. */
    public static function text(string $value, string $what, int $maxLength): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException("{$what} must not be blank.");
        }
        if (mb_strlen($trimmed) > $maxLength) {
            throw new InvalidArgumentException("{$what} must be at most {$maxLength} characters, got ".mb_strlen($trimmed).'.');
        }

        return $trimmed;
    }

    /** A free-text memo: trimmed, and null when blank. */
    public static function optionalText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /** Ids are compared as strings, so 7 and "7" are the same id. null only equals null. */
    public static function sameId(int|string|null $a, int|string|null $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return (string) $a === (string) $b;
    }

    /**
     * The accounting DATE of an instant: its calendar day in ITS OWN timezone.
     * Callers must pass dates in the business timezone (Asia/Dhaka); a journal
     * stamped 2026-03-31 18:30 is a 31 March journal.
     */
    public static function day(DateTimeImmutable $date): string
    {
        return $date->format('Y-m-d');
    }
}
