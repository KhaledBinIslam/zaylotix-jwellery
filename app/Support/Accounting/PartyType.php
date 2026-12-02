<?php

namespace App\Support\Accounting;

/** Who a ledger line is "with". Used for sub-ledger statements (party ledgers). */
enum PartyType: string
{
    case Customer = 'customer';
    case Supplier = 'supplier';
    case Karigar = 'karigar';
    case Employee = 'employee';
    case Partner = 'partner';
}
