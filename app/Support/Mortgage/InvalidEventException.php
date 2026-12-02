<?php

namespace App\Support\Mortgage;

/** An event that cannot be applied to this account (out of order, before the start, after redemption, ...). */
final class InvalidEventException extends MortgageException
{
}
