<?php

namespace App\Support\Accounting;

/**
 * The two directions of a GOLD ledger line, from the point of view of the
 * gold account the line is posted to.
 *
 *   In  - gold flows INTO the account  (debit-like:  it is how an asset grows)
 *   Out - gold flows OUT of the account (credit-like: it is how an asset shrinks)
 *
 * Example: a customer borrows 2 bhori. The shop posts
 *   In  to "Customer gold due"  (the customer now owes us gold)
 *   Out of "Gold stock"          (our stock went down)
 */
enum Direction: string
{
    case In = 'in';
    case Out = 'out';

    public function opposite(): self
    {
        return match ($this) {
            self::In => self::Out,
            self::Out => self::In,
        };
    }

    /** The money-ledger side that plays the same role: In = Debit, Out = Credit. */
    public function side(): Side
    {
        return match ($this) {
            self::In => Side::Debit,
            self::Out => Side::Credit,
        };
    }
}
