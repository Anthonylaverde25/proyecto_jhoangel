<?php

declare(strict_types=1);

namespace App\Core\Enums;

/**
 * Where an animal's breed comes from (D4, D6, D7).
 */
enum BreedSource: string
{
    /** Loaded with the animal (purchase, initial herd): its composition is that of the breed (D2). */
    case DECLARED = 'declared';

    /** Derived from the parents at birth or on a recalculation. */
    case CALCULATED = 'calculated';

    /** Chosen by the operator over the proposal: no recalculation changes it (D4). */
    case MANUAL = 'manual';
}
