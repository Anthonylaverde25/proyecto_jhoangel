<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * The kind of land a part of a paddock is, by its position and its salts. The cases go from the
 * highest to the lowest, the order the screens list them in. LOWLAND is for who knows it is low land
 * but not whether it has salts.
 */
enum PaddockEnvironment: string
{
    case UPLAND = 'UPLAND';
    case MIDSLOPE = 'MIDSLOPE';
    case LOWLAND = 'LOWLAND';
    case SWEET_LOWLAND = 'SWEET_LOWLAND';
    case SALINE_LOWLAND = 'SALINE_LOWLAND';

    public function label(): string
    {
        return match ($this) {
            self::UPLAND => 'Loma',
            self::MIDSLOPE => 'Media loma',
            self::LOWLAND => 'Bajo',
            self::SWEET_LOWLAND => 'Bajo dulce',
            self::SALINE_LOWLAND => 'Bajo salino o alcalino',
        };
    }

    /** Its place from the highest land to the lowest. */
    public function order(): int
    {
        return (int) array_search($this, self::cases(), true);
    }
}
