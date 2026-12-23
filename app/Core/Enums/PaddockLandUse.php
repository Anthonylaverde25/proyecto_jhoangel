<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * What a paddock is for during a period. It says nothing about when the plants were sown: the same
 * oat can be grazed first (FORAGE) and left for grain afterwards (CROP).
 */
enum PaddockLandUse: string
{
    case FORAGE = 'FORAGE';
    case NATURAL = 'NATURAL';
    case STUBBLE = 'STUBBLE';
    case CROP = 'CROP';

    public function label(): string
    {
        return match ($this) {
            self::FORAGE => 'Forraje para pastoreo',
            self::NATURAL => 'Campo natural',
            self::STUBBLE => 'Rastrojo',
            self::CROP => 'Cultivo para cosecha',
        };
    }
}
