<?php

namespace App\Support\Accounting;

use App\Support\Math\Decimal;

/**
 * Gold moved into and out of one group (an account, a party or a purity),
 * with the NET of the two. All values are grams.
 *
 * Orientation - read this before using a number:
 *
 *   netWeight() / netFine()          = IN minus OUT.   Always. Positive means more gold
 *                                      came in than went out. For a party: positive = the
 *                                      party owes the shop gold (e.g. 2 bhori lent, 1 bhori
 *                                      returned = +11.664 g still due), negative = the shop
 *                                      owes the party.
 *   balanceWeight() / balanceFine()  = the same net, but turned to the account's NORMAL
 *                                      direction when this row is a single account:
 *                                      asset/expense accounts: IN - OUT, liability/equity/
 *                                      income accounts: OUT - IN. For party and purity rows
 *                                      (no single account) it equals the plain net.
 *
 * Net weights of DIFFERENT purities are added as plain grams, which is only
 * meaningful per purity; the fine weight is the one number that is always
 * comparable (it is what the journals conserve).
 */
final readonly class GoldBalance
{
    public function __construct(
        public string $key,
        public ?AccountRef $account,
        public ?PartyRef $party,
        public ?string $purity,
        public Decimal $inWeight,
        public Decimal $outWeight,
        public Decimal $inFine,
        public Decimal $outFine,
    ) {
    }

    /** Net weight in grams: in - out. */
    public function netWeight(): Decimal
    {
        return $this->inWeight->sub($this->outWeight);
    }

    /** Net fine (24K-equivalent) grams: in - out. */
    public function netFine(): Decimal
    {
        return $this->inFine->sub($this->outFine);
    }

    /** Net weight on the account's normal side (see class docblock). */
    public function balanceWeight(): Decimal
    {
        return $this->orient($this->netWeight());
    }

    /** Net fine grams on the account's normal side (see class docblock). */
    public function balanceFine(): Decimal
    {
        return $this->orient($this->netFine());
    }

    /** True when nothing is left: both the net weight and the net fine weight are zero. */
    public function isZero(): bool
    {
        return $this->netWeight()->isZero() && $this->netFine()->isZero();
    }

    private function orient(Decimal $net): Decimal
    {
        return $this->account !== null && ! $this->account->type->isDebitNormal() ? $net->neg() : $net;
    }
}
