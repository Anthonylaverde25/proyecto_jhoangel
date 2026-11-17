<?php

declare(strict_types=1);

namespace App\Core\Enums;

enum DehorningStatus: string
{
    case DEHORNED = 'DEHORNED';
    case NOT_RECORDED = 'NOT_RECORDED';

    public function label(): string
    {
        return match ($this) {
            self::DEHORNED => 'Descornado',
            self::NOT_RECORDED => 'Sin descorne registrado',
        };
    }
}
