<?php

namespace App\Support\Sales;

use RuntimeException;

/** The total the cashier saw (expected_total) is no longer the server's price: a rate or a price changed. HTTP 409. */
final class StaleQuoteException extends RuntimeException
{
    /** @param array<string,mixed> $quote the fresh server quote */
    public function __construct(public readonly string $expected, public readonly array $quote)
    {
        parent::__construct(__('sales.err.stale'));
    }
}
