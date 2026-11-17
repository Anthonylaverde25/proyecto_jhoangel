<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** Who recorded a death: the web system, or an AI client on behalf of the user after their confirmation. */
enum DeathSource: string
{
    case MANUAL = 'MANUAL';
    case AI = 'AI';

    public function label(): string
    {
        return match ($this) {
            self::MANUAL => 'Manual',
            self::AI => 'Asistente de IA',
        };
    }
}
