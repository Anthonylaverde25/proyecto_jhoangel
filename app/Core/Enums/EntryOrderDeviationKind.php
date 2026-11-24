<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * What an entry order did differently from its plan. Recorded after the fact, never blocking.
 */
enum EntryOrderDeviationKind: string
{
    /** Caravans of a reception entered another batch than the distribution in force said. */
    case DESTINATION = 'DESTINATION';
    /** The distribution changed after the purchase was confirmed. */
    case PLAN = 'PLAN';

    public function label(): string
    {
        return match ($this) {
            self::DESTINATION => 'Destino distinto al planificado',
            self::PLAN => 'Distribución cambiada',
        };
    }
}
