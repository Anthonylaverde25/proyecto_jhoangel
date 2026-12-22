<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** How the pregnant females of a Recría batch became Cría. */
enum BreedingStepKind: string
{
    // Transferred to a Cría batch that was already there.
    case EXISTING_BATCH = 'EXISTING_BATCH';
    // Transferred to a Cría batch made for them.
    case NEW_BATCH = 'NEW_BATCH';
    // Nobody moved: the batch itself changed activity.
    case WHOLE_BATCH = 'WHOLE_BATCH';

    public function movesAnimals(): bool
    {
        return $this !== self::WHOLE_BATCH;
    }
}
