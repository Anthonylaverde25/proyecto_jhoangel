<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Why a batch, or one of its females, is in a service order: the user chose it for the service, or it
 * was left with the bulls without planning it. Asked to the user, never deduced from the facts.
 */
enum ServiceEntryKind: string
{
    case CHOSEN = 'CHOSEN';
    case UNPLANNED = 'UNPLANNED';

    public function label(): string
    {
        return match ($this) {
            self::CHOSEN => 'En servicio',
            self::UNPLANNED => 'Exposición no planificada',
        };
    }
}
