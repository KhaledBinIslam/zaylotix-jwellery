<?php

namespace App\Support\Gold;

use App\Support\Math\Decimal;
use App\Support\Math\RoundingMode;
use InvalidArgumentException;
use JsonSerializable;
use Stringable;

/**
 * An exact weight, stored canonically in GRAMS as a Decimal.
 *
 * Bangladesh traditional units (these are physical unit definitions, not
 * tenant business settings, so they are constants — not configuration):
 *
 *      1 bhori = 11.664 g  = 16 ana
 *      1 ana   =  0.729 g  =  6 ratti
 *      1 ratti =  0.1215 g = 10 point
 *      1 point =  0.01215 g
 *
 * Any WHOLE number of points (and therefore any whole number of ratti, ana or
 * bhori) converts to grams with at most 5 decimal places (0.01215 × n), which
 * is why persisted weights use DECIMAL(16,5): a jeweller's "3 bhori 2 ana 1
 * ratti 4 point" is stored exactly. A FRACTIONAL point (0.5 point = 0.006075 g)
 * needs a 6th decimal, so it is rounded once, explicitly, in toDatabase().
 * The reverse direction (grams → bhori) is generally not exact, so it is for
 * display and takes an explicit scale.
 *
 * Immutable. All arithmetic is exact; rounding only happens when you ask for
 * a bounded representation (toDatabase(), bhori($scale), breakdown()).
 */
final class Weight implements JsonSerializable, Stringable
{
    public const GRAMS_PER_BHORI = '11.664';

    /** Derived exactly: 11.664 / 16, / 6, / 10. Kept as literals so conversion INTO grams is a pure multiplication. */
    public const GRAMS_PER_ANA = '0.729';

    public const GRAMS_PER_RATTI = '0.1215';

    public const GRAMS_PER_POINT = '0.01215';

    public const ANA_PER_BHORI = 16;

    public const RATTI_PER_ANA = 6;

    public const POINT_PER_RATTI = 10;

    /** Points in one bhori: 16 × 6 × 10. */
    public const POINT_PER_BHORI = 960;

    /** Decimal places persisted for a weight in grams (DECIMAL(16,5)). */
    public const DB_SCALE = 5;

    private function __construct(private readonly Decimal $grams)
    {
    }

    // ------------------------------------------------------------------ construction

    public static function zero(): self
    {
        return new self(Decimal::zero());
    }

    public static function fromGrams(mixed $grams): self
    {
        return new self(Decimal::of($grams));
    }

    public static function fromMilligrams(mixed $milligrams): self
    {
        return new self(Decimal::of($milligrams)->mul('0.001'));
    }

    public static function fromBhori(mixed $bhori): self
    {
        return new self(Decimal::of($bhori)->mul(self::GRAMS_PER_BHORI));
    }

    public static function fromAna(mixed $ana): self
    {
        return new self(Decimal::of($ana)->mul(self::GRAMS_PER_ANA));
    }

    public static function fromRatti(mixed $ratti): self
    {
        return new self(Decimal::of($ratti)->mul(self::GRAMS_PER_RATTI));
    }

    public static function fromPoint(mixed $point): self
    {
        return new self(Decimal::of($point)->mul(self::GRAMS_PER_POINT));
    }

    /**
     * The way a jeweller says a weight: "2 bhori 3 ana 4 ratti 5 point".
     * Components may be fractional but none may be negative; the total is exact.
     */
    public static function fromBhoriAnaRattiPoint(mixed $bhori = 0, mixed $ana = 0, mixed $ratti = 0, mixed $point = 0): self
    {
        $parts = [Decimal::of($bhori), Decimal::of($ana), Decimal::of($ratti), Decimal::of($point)];
        foreach ($parts as $p) {
            if ($p->isNegative()) {
                throw new InvalidArgumentException('Weight components cannot be negative; use sub() to subtract weights.');
            }
        }

        $points = $parts[0]->mul(self::POINT_PER_BHORI)
            ->add($parts[1]->mul(self::RATTI_PER_ANA * self::POINT_PER_RATTI))
            ->add($parts[2]->mul(self::POINT_PER_RATTI))
            ->add($parts[3]);

        return self::fromPoints($points);
    }

    /** points × 0.01215 g — exact (a pure multiplication by a 5-decimal constant). */
    private static function fromPoints(Decimal $points): self
    {
        return new self($points->mul(self::GRAMS_PER_POINT));
    }

    // ------------------------------------------------------------------ reading

    public function grams(): Decimal
    {
        return $this->grams;
    }

    public function milligrams(): Decimal
    {
        return $this->grams->mul(1000);
    }

    /** Bhori with a bounded scale (display; not exact in general). */
    public function bhori(int $scale = 4, RoundingMode $mode = RoundingMode::HalfUp): Decimal
    {
        return $this->grams->div(self::GRAMS_PER_BHORI, $scale, $mode);
    }

    /** Total points (the smallest traditional unit), bounded scale. */
    public function points(int $scale = 2, RoundingMode $mode = RoundingMode::HalfUp): Decimal
    {
        return $this->grams->div(self::GRAMS_PER_POINT, $scale, $mode);
    }

    /**
     * Decompose into the jeweller's notation. Points are rounded to $pointScale
     * FIRST and the rest is derived from that total, so a value that rounds up
     * to "10 point" correctly carries into ratti (and so on) instead of printing "10".
     *
     * @return array{bhori: int, ana: int, ratti: int, point: Decimal, negative: bool}
     */
    public function breakdown(int $pointScale = 2): array
    {
        $negative = $this->grams->isNegative();
        $total = $this->grams->abs()->div(self::GRAMS_PER_POINT, $pointScale, RoundingMode::HalfUp);

        $bhori = $total->div(self::POINT_PER_BHORI, 0, RoundingMode::Down);
        $rest = $total->sub($bhori->mul(self::POINT_PER_BHORI));

        $anaPoints = self::RATTI_PER_ANA * self::POINT_PER_RATTI;
        $ana = $rest->div($anaPoints, 0, RoundingMode::Down);
        $rest = $rest->sub($ana->mul($anaPoints));

        $ratti = $rest->div(self::POINT_PER_RATTI, 0, RoundingMode::Down);
        $point = $rest->sub($ratti->mul(self::POINT_PER_RATTI));

        return [
            'bhori' => (int) $bhori->toString(),
            'ana' => (int) $ana->toString(),
            'ratti' => (int) $ratti->toString(),
            'point' => $point,
            'negative' => $negative && ! $total->isZero(),
        ];
    }

    /** "2 ভরি 3 আনা 4 রতি 5 পয়েন্ট" (bn) or "2 bhori 3 ana 4 ratti 5 point" (en); zero components are omitted. */
    public function format(string $locale = 'en', int $pointScale = 2): string
    {
        $b = $this->breakdown($pointScale);
        $labels = $locale === 'bn'
            ? ['bhori' => 'ভরি', 'ana' => 'আনা', 'ratti' => 'রতি', 'point' => 'পয়েন্ট']
            : ['bhori' => 'bhori', 'ana' => 'ana', 'ratti' => 'ratti', 'point' => 'point'];

        $parts = [];
        foreach (['bhori', 'ana', 'ratti'] as $unit) {
            if ($b[$unit] > 0) {
                $parts[] = $b[$unit].' '.$labels[$unit];
            }
        }
        if (! $b['point']->isZero()) {
            $parts[] = $b['point']->toString().' '.$labels['point'];
        }
        if ($parts === []) {
            return '0 '.$labels['point'];
        }

        return ($b['negative'] ? '-' : '').implode(' ', $parts);
    }

    /**
     * The value to persist in a DECIMAL(16,5) grams column. Weights entered in any
     * traditional unit are exact at this scale; a computed weight (e.g. net × purity)
     * is rounded here, once, at the boundary.
     */
    public function toDatabase(RoundingMode $mode = RoundingMode::HalfUp): string
    {
        return $this->grams->toScale(self::DB_SCALE, $mode);
    }

    // ------------------------------------------------------------------ arithmetic (exact)

    public function add(self $other): self
    {
        return new self($this->grams->add($other->grams));
    }

    public function sub(self $other): self
    {
        return new self($this->grams->sub($other->grams));
    }

    /** Scale by a factor — e.g. purity (fine weight) or a wastage percentage expressed as a fraction. */
    public function mul(mixed $factor): self
    {
        return new self($this->grams->mul($factor));
    }

    public function neg(): self
    {
        return new self($this->grams->neg());
    }

    public function abs(): self
    {
        return new self($this->grams->abs());
    }

    public function cmp(self $other): int
    {
        return $this->grams->cmp($other->grams);
    }

    public function eq(self $other): bool
    {
        return $this->cmp($other) === 0;
    }

    public function lt(self $other): bool
    {
        return $this->cmp($other) < 0;
    }

    public function gt(self $other): bool
    {
        return $this->cmp($other) > 0;
    }

    public function isZero(): bool
    {
        return $this->grams->isZero();
    }

    public function isNegative(): bool
    {
        return $this->grams->isNegative();
    }

    public function __toString(): string
    {
        return $this->grams->toString().' g';
    }

    public function jsonSerialize(): array
    {
        return ['grams' => $this->grams->toString()];
    }
}
