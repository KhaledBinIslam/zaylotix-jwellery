<?php

namespace App\Support\Inventory;

use InvalidArgumentException;

/**
 * A weight (or fineness) the inventory rules refuse. Pure PHP — no framework — so the weight arithmetic can be
 * unit-tested on its own; StockService turns it into a translated validation message on the right form field.
 */
class InvalidWeightException extends InvalidArgumentException
{
    public const NOT_A_NUMBER = 'not_a_number';

    public const NEGATIVE = 'negative';

    public const TOO_MANY_DECIMALS = 'too_many_decimals';

    public const TOO_LARGE = 'too_large';

    public const GROSS_NOT_POSITIVE = 'gross_not_positive';

    public const STONE_NOT_LESS_THAN_GROSS = 'stone_not_less_than_gross';

    public const BAD_FINENESS = 'bad_fineness';

    public function __construct(public readonly string $field, public readonly string $reason)
    {
        parent::__construct("Invalid {$field}: {$reason}");
    }
}
