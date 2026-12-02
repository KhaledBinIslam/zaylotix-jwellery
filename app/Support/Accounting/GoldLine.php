<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;

/**
 * One line of the GOLD ledger: gold of a given purity moving INTO or OUT OF a
 * gold account.
 *
 *  - weightGrams: the net weight of that gold as it is (e.g. 23.328 g of 22K)
 *  - fineGrams:   its 24K-equivalent pure-gold content (e.g. 21.384 g)
 *
 * The caller supplies both: this library does not know the purity table. It
 * only guards what must always be true - positive weights, at most 5 decimals
 * (the persisted DECIMAL(16,5) scale), and fine <= net (a purity cannot exceed
 * 100%, which also catches swapped arguments).
 *
 * Conservation (checked per journal) is on FINE grams, never on net weight:
 * handing over 22K and receiving 24K of equal pure content is a valid transfer.
 *
 * The purity code is normalised (trimmed, upper-cased) so "22k" and "22K" are
 * one purity in every report.
 */
final readonly class GoldLine
{
    /** Decimal places of a gold weight in grams. */
    public const SCALE = 5;

    public string $purity;

    public ?string $memo;

    public function __construct(
        public AccountRef $account,
        public Direction $direction,
        string $purity,
        public Decimal $weightGrams,
        public Decimal $fineGrams,
        public ?PartyRef $party = null,
        ?string $memo = null,
    ) {
        if ($account->unit !== Unit::Gold) {
            throw InvalidJournalException::wrongUnit($account, Unit::Gold);
        }

        $code = strtoupper(trim($purity));
        if (preg_match('/^[A-Z0-9][A-Z0-9 .\/-]{0,15}$/', $code) !== 1) {
            throw InvalidJournalException::because(sprintf(
                "Purity code '%s' for account %s is invalid: use 1 to 16 letters, digits, spaces, '.', '/' or '-' (for example 22K or 916).",
                $purity,
                $account->label(),
            ));
        }
        $this->purity = $code;

        foreach ([['Net weight', $weightGrams], ['Fine weight', $fineGrams]] as [$what, $value]) {
            if (! $value->isPositive()) {
                throw InvalidJournalException::nonPositive($what.' (grams)', $value, $account);
            }
            if ($value->scale() > self::SCALE) {
                throw InvalidJournalException::tooPrecise($what.' (grams)', $value, self::SCALE, $account);
            }
        }

        if ($fineGrams->gt($weightGrams)) {
            throw InvalidJournalException::because(sprintf(
                'Fine weight %s g cannot exceed net weight %s g for account %s (purity above 100%%); were the arguments swapped?',
                $fineGrams->toString(),
                $weightGrams->toString(),
                $account->label(),
            ));
        }

        $this->memo = Guard::optionalText($memo);
    }

    /** Gold flows INTO the account. @param string|int|Decimal $weightGrams floats are rejected */
    public static function in(AccountRef $account, string $purity, mixed $weightGrams, mixed $fineGrams, ?PartyRef $party = null, ?string $memo = null): self
    {
        return new self($account, Direction::In, $purity, Decimal::of($weightGrams), Decimal::of($fineGrams), $party, $memo);
    }

    /** Gold flows OUT OF the account. @param string|int|Decimal $weightGrams floats are rejected */
    public static function out(AccountRef $account, string $purity, mixed $weightGrams, mixed $fineGrams, ?PartyRef $party = null, ?string $memo = null): self
    {
        return new self($account, Direction::Out, $purity, Decimal::of($weightGrams), Decimal::of($fineGrams), $party, $memo);
    }

    /** The same line in the opposite direction - the building block of a reversal. */
    public function mirrored(): self
    {
        return new self($this->account, $this->direction->opposite(), $this->purity, $this->weightGrams, $this->fineGrams, $this->party, $this->memo);
    }

    /** Canonical text of everything that defines the line; used to compare lines exactly. */
    public function signature(): string
    {
        return (string) json_encode([
            $this->direction->value,
            $this->account->key(),
            $this->purity,
            $this->weightGrams->toString(),
            $this->fineGrams->toString(),
            $this->party?->key(),
            $this->memo,
        ], JSON_UNESCAPED_UNICODE);
    }
}
