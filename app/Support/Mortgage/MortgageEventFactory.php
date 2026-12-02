<?php

namespace App\Support\Mortgage;

use InvalidArgumentException;

/**
 * Builds events from storage-shaped arrays (the inverse of MortgageEvent::toArray()):
 *
 *   ['type' => 'payment',            'date' => 'Y-m-d', 'amount' => '5000', 'allocation' => null|'interest_first'|'principal_first']
 *   ['type' => 'principal_increase', 'date' => 'Y-m-d', 'amount' => '10000']
 *   ['type' => 'renewal',            'date' => 'Y-m-d', 'new_maturity' => 'Y-m-d', 'interest_settled' => bool]
 *   ['type' => 'extension',          'date' => 'Y-m-d', 'new_maturity' => 'Y-m-d']
 */
final class MortgageEventFactory
{
    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): MortgageEvent
    {
        $type = EventType::tryFrom((string) ($data['type'] ?? ''));

        return match ($type) {
            EventType::Payment => PaymentEvent::on(
                self::required($data, 'date'),
                self::required($data, 'amount'),
                isset($data['allocation']) ? self::allocation($data['allocation']) : null,
            ),
            EventType::PrincipalIncrease => PrincipalIncreaseEvent::on(
                self::required($data, 'date'),
                self::required($data, 'amount'),
            ),
            EventType::Renewal => RenewalEvent::on(
                self::required($data, 'date'),
                self::required($data, 'new_maturity'),
                self::flag($data['interest_settled'] ?? false),
            ),
            EventType::Extension => ExtensionEvent::on(
                self::required($data, 'date'),
                self::required($data, 'new_maturity'),
            ),
            default => throw new InvalidArgumentException('Unknown or unsupported mortgage event type: '.var_export($data['type'] ?? null, true).'.'),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<MortgageEvent>
     */
    public static function fromArrays(array $rows): array
    {
        return array_map(self::fromArray(...), array_values($rows));
    }

    /** @param  array<string, mixed>  $data */
    private static function required(array $data, string $key): mixed
    {
        if (! array_key_exists($key, $data) || $data[$key] === null) {
            throw new InvalidArgumentException("Mortgage event field '{$key}' is required.");
        }

        return $data[$key];
    }

    /** true/false, or the 1/0 (int or string) a database boolean column hands back. */
    private static function flag(mixed $value): bool
    {
        return match (true) {
            is_bool($value) => $value,
            $value === 1, $value === '1' => true,
            $value === 0, $value === '0' => false,
            default => throw new InvalidArgumentException("interest_settled must be a boolean, got ".var_export($value, true).'.'),
        };
    }

    private static function allocation(mixed $value): AllocationOrder
    {
        $order = is_string($value) ? AllocationOrder::tryFrom($value) : null;

        return $order ?? throw new InvalidArgumentException('Unknown allocation order: '.var_export($value, true).'.');
    }
}
