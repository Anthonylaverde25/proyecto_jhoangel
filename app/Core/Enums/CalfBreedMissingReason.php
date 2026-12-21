<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Why no breed could be proposed for a calf (3.1). The calf is registered anyway (D8).
 */
enum CalfBreedMissingReason: string
{
    /** The possible sires of the service differ in composition (D5). */
    case SIRE_PENDING = 'SIRE_PENDING';

    /** The dam has no breed loaded. */
    case DAM_WITHOUT_BREED = 'DAM_WITHOUT_BREED';

    /** The sire, bull or semen, has no breed loaded. */
    case SIRE_WITHOUT_BREED = 'SIRE_WITHOUT_BREED';

    /** A calving without a service nor a sire loaded. */
    case NO_SIRE = 'NO_SIRE';

    /** The catalog has no crossbred breed ("Cruza") to propose. */
    case NO_CROSSBRED_BREED = 'NO_CROSSBRED_BREED';

    public function label(): string
    {
        return match ($this) {
            self::SIRE_PENDING => 'Falta confirmar el padre',
            self::DAM_WITHOUT_BREED => 'La madre no tiene raza',
            self::SIRE_WITHOUT_BREED => 'El padre no tiene raza',
            self::NO_SIRE => 'No se sabe el padre',
            self::NO_CROSSBRED_BREED => 'Falta la raza «Cruza» en el catálogo',
        };
    }
}
