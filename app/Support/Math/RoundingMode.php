<?php

namespace App\Support\Math;

/**
 * How a value is brought to a fixed number of decimal places.
 *
 * Money rounding is a business policy, not a math constant, so callers choose
 * it explicitly (and a tenant setting will pick the default in a later phase).
 */
enum RoundingMode: string
{
    /** Nearest; an exact tie goes AWAY from zero. The common "commercial" rule: 2.5 → 3, -2.5 → -3. */
    case HalfUp = 'half_up';

    /** Nearest; an exact tie goes to the even neighbour ("banker's rounding"): 2.5 → 2, 3.5 → 4. */
    case HalfEven = 'half_even';

    /** Nearest; an exact tie goes TOWARD zero: 2.5 → 2, -2.5 → -2. */
    case HalfDown = 'half_down';

    /** Toward zero (truncate). */
    case Down = 'down';

    /** Away from zero whenever any remainder exists. */
    case Up = 'up';

    /** Toward negative infinity. */
    case Floor = 'floor';

    /** Toward positive infinity. */
    case Ceiling = 'ceiling';
}
