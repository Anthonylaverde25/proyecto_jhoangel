<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * What kind of place a paddock is (P10). It does not change the batch's management system (P4): a
 * pasture batch shut two days in a pen is still a pasture batch.
 */
enum PaddockKind: string
{
    case PASTURE = 'PASTURE';
    case PEN = 'PEN';

    public function label(): string
    {
        return match ($this) {
            self::PASTURE => 'Potrero',
            self::PEN => 'Corral',
        };
    }
}
