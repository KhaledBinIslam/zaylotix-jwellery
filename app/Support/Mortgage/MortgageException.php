<?php

namespace App\Support\Mortgage;

use DomainException;

/**
 * Base class for every business-rule rejection raised by the mortgage engine, so a caller
 * can catch them all in one place. (Malformed INPUT — a float, a bad date string, a
 * negative rate — is a plain InvalidArgumentException, like the Decimal class.)
 */
class MortgageException extends DomainException
{
}
