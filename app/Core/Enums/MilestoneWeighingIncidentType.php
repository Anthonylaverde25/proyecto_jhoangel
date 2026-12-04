<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Something that went wrong with a milestone weighing. Weighing later is normal field work and
 * raises nothing; these are raised only when the operator declares a problem, or by the system
 * when the scale runs out.
 */
enum MilestoneWeighingIncidentType: string
{
    case SCALE_BROKEN = 'SCALE_BROKEN';
    case NO_SCALE = 'NO_SCALE';
    case ANIMAL_NOT_WEIGHABLE = 'ANIMAL_NOT_WEIGHABLE';
    case OTHER = 'OTHER';
    /** Raised by the system: the scale ran out with calves still unweighed. */
    case EXPIRED = 'EXPIRED';

    public function label(): string
    {
        return match ($this) {
            self::SCALE_BROKEN => 'Balanza descompuesta',
            self::NO_SCALE => 'No había balanza',
            self::ANIMAL_NOT_WEIGHABLE => 'No se pudo pesar al animal',
            self::OTHER => 'Otro',
            self::EXPIRED => 'Quedó sin pesar',
        };
    }

    /** The reasons an operator may declare (EXPIRED is the system's). */
    public static function declarable(): array
    {
        return [self::SCALE_BROKEN, self::NO_SCALE, self::ANIMAL_NOT_WEIGHABLE, self::OTHER];
    }
}
