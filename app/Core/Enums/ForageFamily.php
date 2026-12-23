<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** Botanical group of a forage. */
enum ForageFamily: string
{
    case GRASS = 'GRASS';
    case LEGUME = 'LEGUME';
    case OTHER = 'OTHER';

    public function label(): string
    {
        return match ($this) {
            self::GRASS => 'Gramínea',
            self::LEGUME => 'Leguminosa',
            self::OTHER => 'Otra',
        };
    }
}
