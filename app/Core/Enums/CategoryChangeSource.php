<?php

declare(strict_types=1);

namespace App\Core\Enums;

enum CategoryChangeSource: string
{
    case CASTRATION = 'CASTRATION';
    case GESTATION = 'GESTATION';
    // Changed by hand from the web system: no document behind it.
    case MANUAL = 'MANUAL';
    // Changed by an AI client (assistant or MCP) on behalf of the user, after their confirmation.
    case AI = 'AI';

    public function label(): string
    {
        return match ($this) {
            self::CASTRATION => 'Castración',
            self::GESTATION => 'Gestación',
            self::MANUAL => 'Manual',
            self::AI => 'Asistente de IA',
        };
    }
}

