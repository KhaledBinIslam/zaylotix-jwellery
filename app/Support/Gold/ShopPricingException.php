<?php

namespace App\Support\Gold;

use RuntimeException;

/** A pricing input or shop setting that cannot be turned into a valid quote. The message is safe to show the user. */
class ShopPricingException extends RuntimeException
{
}
