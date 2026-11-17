<?php

declare(strict_types=1);

namespace App\Core\Enums;

enum DehorningMethod: string
{
    case CAUSTIC_PASTE = 'CAUSTIC_PASTE';
    case HOT_IRON = 'HOT_IRON';
    case GUILLOTINE = 'GUILLOTINE';
    case SAW_WIRE = 'SAW_WIRE';
    case SURGICAL = 'SURGICAL';
    case TIPPING = 'TIPPING';
    case OTHER = 'OTHER';

    public function label(): string
    {
        return match ($this) {
            self::CAUSTIC_PASTE => 'Pasta cáustica / desbotone',
            self::HOT_IRON => 'Termocauterio / hierro caliente',
            self::GUILLOTINE => 'Guillotina / descornadora',
            self::SAW_WIRE => 'Sierra / alambre obstétrico',
            self::SURGICAL => 'Quirúrgico',
            self::TIPPING => 'Despunte',
            self::OTHER => 'Otro',
        };
    }
}
