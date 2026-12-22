<?php

declare(strict_types=1);

namespace App\Core\Enums;

/** What the user answers about the pregnant females of a Recría batch. */
enum BreedingStepAnswer: string
{
    case EXISTING_BATCH = 'EXISTING_BATCH';
    case NEW_BATCH = 'NEW_BATCH';
    case WHOLE_BATCH = 'WHOLE_BATCH';
    // They will not calve here: they stay, and nobody asks again during this pregnancy.
    case FOR_SALE = 'FOR_SALE';
    // They stay and the batch keeps a notice until it is decided.
    case LATER = 'LATER';

    /** The step it records, or null when they do not become Cría. */
    public function kind(): ?BreedingStepKind
    {
        return BreedingStepKind::tryFrom($this->value);
    }

    /** Whether it can be said of the ones that do not pass when only some do. */
    public function answersForTheRest(): bool
    {
        return $this->kind() === null;
    }
}
