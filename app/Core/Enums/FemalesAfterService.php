<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * An order ends its service in a paddock it shares with another order's bulls (a juntada): what
 * happens with its females that are still there.
 */
enum FemalesAfterService: string
{
    /** They leave the paddock the same day: their service ends with the withdrawal. */
    case MOVE_OUT = 'MOVE_OUT';
    /** They stay with the other order's bulls, who remain possible sires until they leave. */
    case STAY_WITH_BULLS = 'STAY_WITH_BULLS';
}
