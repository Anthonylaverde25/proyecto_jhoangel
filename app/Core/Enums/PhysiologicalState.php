<?php

declare(strict_types=1);

namespace App\Core\Enums;

enum PhysiologicalState: string
{
    case IN_SERVICE = 'in_service';
    /** In a running service with a calf at foot: both facts matter to the herd. */
    case IN_SERVICE_LACTATING = 'in_service_lactating';
    case PREGNANT_LACTATING = 'pregnant_lactating';
    case PREGNANT_DRY = 'pregnant_dry';
    case EMPTY_LACTATING = 'empty_lactating';
    case EMPTY_DRY = 'empty_dry';
    /** She lost her calf at calving or by a late abortion: milk without a calf, a possible nurse cow. */
    case CALF_LOST_LACTATING = 'calf_lost_lactating';
    /** She lost her calf and has not been in service since: fertile, not a service failure. */
    case CALF_LOST = 'calf_lost';
    case CALVED = 'calved';
    case UNKNOWN = 'unknown';

    /**
     * Get a human-readable descriptive label in Spanish for presentation.
     */
    public function label(): string
    {
        return match ($this) {
            self::IN_SERVICE          => 'En Servicio / Entore',
            self::IN_SERVICE_LACTATING => 'En servicio · con cría al pie',
            self::PREGNANT_LACTATING  => 'Preñada y Lactando',
            self::PREGNANT_DRY        => 'Preñada y Seca',
            self::EMPTY_LACTATING     => 'Vacía y Lactando',
            self::EMPTY_DRY           => 'Vacía y Seca',
            self::CALF_LOST_LACTATING => 'Recién parida sin cría',
            self::CALF_LOST           => 'Vacía · cría perdida',
            self::CALVED              => 'Parida Reciente',
            // Only animals the state does not apply to: males, calves at foot, non-breeding categories.
            self::UNKNOWN             => 'No aplica',
        };
    }
}
