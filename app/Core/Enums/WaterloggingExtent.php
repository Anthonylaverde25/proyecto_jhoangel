<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * How much of a paddock the water took. Only what is seen in the field: whether the batch can still
 * graze there is the person's decision, and it is not stored.
 */
enum WaterloggingExtent: string
{
    case PARTIAL = 'PARTIAL';
    case TOTAL = 'TOTAL';

    public function label(): string
    {
        return match ($this) {
            self::PARTIAL => 'Una parte',
            self::TOTAL => 'Todo el potrero',
        };
    }
}
