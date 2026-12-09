<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Place;

use App\Core\ValueObjects\SireFacts;

/**
 * An animal in the place where bulls are about to go out, with what the occupancy rules need to
 * know of it. Males carry their sire facts; females their breeding state.
 */
final readonly class PlaceAnimal
{
    public function __construct(
        public int $id,
        public string $tag,
        public bool $female,
        public bool $reproductiveCategory,
        public bool $breedingEligible,
        public ?string $exclusionLabel,
        public bool $pregnant,
        public bool $weaned,
        public ?SireFacts $sire = null,
    ) {
    }
}
