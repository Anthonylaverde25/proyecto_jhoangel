<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/** A batch in a paddock today, since the day it entered. */
final readonly class PaddockOccupant
{
    public function __construct(
        public int $paddockId,
        public string $enteredOn,
        public PaddockBatch $batch,
    ) {
    }
}
