<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * What the user said about heifers that entered a service with another destination: they stay as
 * replacement females, or it is decided after the tacto.
 */
enum HeiferDestination: string
{
    case REPLACEMENT = 'REPLACEMENT';
    case UNDECIDED = 'UNDECIDED';
}
