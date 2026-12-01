<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Vital and location status of an animal node in the pedigree graph.
 * Precedence: DEAD > EXITED > EXTERNAL (farm_id != null) > IN_HERD.
 */
enum VitalStatus: string
{
    case IN_HERD = 'IN_HERD';
    case EXTERNAL = 'EXTERNAL';
    case DEAD = 'DEAD';
    case EXITED = 'EXITED';

    public function isInHerd(): bool
    {
        return $this === self::IN_HERD;
    }
}
