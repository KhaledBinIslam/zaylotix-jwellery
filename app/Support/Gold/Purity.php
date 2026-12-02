<?php

declare(strict_types=1);

namespace App\Support\Gold;

use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * The purity of a metal: what fraction of an alloy's weight is the pure metal.
 *
 * A shop quotes a SEPARATE rate for every purity (22K, 21K, 18K, traditional ...),
 * so a Purity is an identity (code/label) plus the one number needed for stock
 * and ledger work — the fineness, a Decimal fraction in (0, 1].
 *
 *      fineWeight = netWeight × fineness          (rounded once, to 5 decimals, HALF_UP)
 *
 * Fineness is NOT a tenant "business rule" for the standard karats — 22K is
 * 22/24 by definition — but tenants also define their own grades (a hallmark
 * "916" is 0.916, not 0.91666…; "Traditional / সনাতন" is whatever the shop says),
 * so those come in through custom().
 *
 * Immutable. Floats are rejected (see Decimal::of()).
 */
final readonly class Purity implements JsonSerializable, Stringable
{
    public const GOLD = 'gold';

    public const SILVER = 'silver';

    /** Pure gold. */
    public const MAX_KARAT = 24;

    /** Decimal places kept when a karat is turned into a fraction (22 / 24 = 0.9166666667). */
    public const FINENESS_SCALE = 10;

    private const CODE_MAX_LENGTH = 40;

    private function __construct(
        public string $code,
        public string $label,
        public string $metal,
        public ?Decimal $karat,
        public Decimal $fineness,
    ) {
    }

    // ------------------------------------------------------------------ factories

    /**
     * A standard gold karat: fineness = karat / 24, computed at scale 10, HALF_UP
     * (22K → 0.9166666667, 21K → 0.875, 18K → 0.75, 24K → 1).
     *
     * @param  mixed  $karat  in (0, 24]; string|int|Decimal (floats rejected)
     */
    public static function karat(mixed $karat, ?string $label = null): self
    {
        $k = Decimal::of($karat);
        if (! $k->isPositive() || $k->gt(self::MAX_KARAT)) {
            throw new InvalidArgumentException("Karat must be greater than 0 and at most 24, got {$k}.");
        }

        $code = $k->toString().'K';

        return self::build($code, $label ?? $code, self::GOLD, $k, $k->div(self::MAX_KARAT, self::FINENESS_SCALE, RoundingMode::HalfUp));
    }

    /**
     * A tenant-defined grade: "TRAD" / সনাতন, a hallmark "22K-916" at 0.916, an old-stock grade ...
     *
     * @param  mixed  $fineness  fraction of pure metal in (0, 1]; string|int|Decimal (floats rejected)
     */
    public static function custom(string $code, mixed $fineness, ?string $label = null, string $metal = self::GOLD): self
    {
        return self::build($code, $label ?? $code, $metal, null, Decimal::of($fineness));
    }

    /**
     * A silver grade given as a fraction, e.g. Purity::silver('0.925') (sterling).
     * Default code is "S" + per-mille ("S925"), default label "Silver 925".
     */
    public static function silver(mixed $fineness, ?string $code = null, ?string $label = null): self
    {
        $f = Decimal::of($fineness);
        $permille = $f->mul(1000)->toString();

        return self::build($code ?? 'S'.$permille, $label ?? 'Silver '.$permille, self::SILVER, null, $f);
    }

    private static function build(string $code, string $label, string $metal, ?Decimal $karat, Decimal $fineness): self
    {
        $code = trim($code);
        if ($code === '' || mb_strlen($code) > self::CODE_MAX_LENGTH) {
            throw new InvalidArgumentException('Purity code must be 1 to '.self::CODE_MAX_LENGTH.' characters.');
        }

        $label = trim($label);
        if ($label === '') {
            throw new InvalidArgumentException('Purity label cannot be blank.');
        }

        if ($metal !== self::GOLD && $metal !== self::SILVER) {
            throw new InvalidArgumentException("Metal must be 'gold' or 'silver', got '{$metal}'.");
        }

        // checked on the FINAL fineness, so a karat so small that 22/24 rounds to 0 is rejected too
        if (! $fineness->isPositive() || $fineness->gt(1)) {
            throw new InvalidArgumentException("Fineness must be greater than 0 and at most 1, got {$fineness}.");
        }

        return new self($code, $label, $metal, $karat, $fineness);
    }

    // ------------------------------------------------------------------ behaviour

    /**
     * The pure-metal content of $net: net × fineness, rounded ONCE to the 5 decimals a
     * persisted weight has (DECIMAL(16,5)), HALF_UP.
     */
    public function fineWeight(Weight $net): Weight
    {
        return Weight::fromGrams($net->grams()->mul($this->fineness)->round(Weight::DB_SCALE, RoundingMode::HalfUp));
    }

    public function isGold(): bool
    {
        return $this->metal === self::GOLD;
    }

    public function isSilver(): bool
    {
        return $this->metal === self::SILVER;
    }

    /** @return array{code: string, label: string, metal: string, karat: ?string, fineness: string} */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'label' => $this->label,
            'metal' => $this->metal,
            'karat' => $this->karat?->toString(),
            'fineness' => $this->fineness->toString(),
        ];
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __toString(): string
    {
        return $this->code;
    }
}
