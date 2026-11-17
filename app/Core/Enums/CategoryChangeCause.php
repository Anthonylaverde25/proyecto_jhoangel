<?php

declare(strict_types=1);

namespace App\Core\Enums;

enum CategoryChangeCause: string
{
    case CASTRATION = 'CASTRATION';
    case CORRECTION = 'CORRECTION';
    case ABORTION_AS_CALVING = 'ABORTION_AS_CALVING';
    case STILLBIRTH = 'STILLBIRTH';
    // A live calf: the heifer calved and is a cow from now on.
    case CALVING = 'CALVING';
    // A manual change the owner decides (torito -> toro, ternero -> novillito).
    case MANAGEMENT_DECISION = 'MANAGEMENT_DECISION';
    // A replacement heifer moved to an Invernada batch: she stays a heifer, no longer replacement.
    case SENT_TO_FATTENING = 'SENT_TO_FATTENING';

    /**
     * The causes that turn a heifer into a cow because she calved: her first calving. An abortion
     * counts only when the user declared it as a calving ("Pasa a vaca").
     *
     * @return list<self>
     */
    public static function firstCalvingCauses(): array
    {
        return [self::CALVING, self::STILLBIRTH, self::ABORTION_AS_CALVING];
    }

    public function label(): string
    {
        return match ($this) {
            self::CASTRATION => 'Castración',
            self::CORRECTION => 'Corrección',
            self::ABORTION_AS_CALVING => 'Aborto declarado como parto',
            self::STILLBIRTH => 'Nació muerto',
            self::CALVING => 'Parto',
            self::MANAGEMENT_DECISION => 'Decisión de manejo',
            self::SENT_TO_FATTENING => 'Pasó a Invernada',
        };
    }
}

