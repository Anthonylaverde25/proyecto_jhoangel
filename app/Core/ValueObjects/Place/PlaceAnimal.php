<?php

declare(strict_types=1);

namespace App\Core\ValueObjects\Place;

use App\Core\ValueObjects\SireFacts;

/**
 * An animal in the place where bulls are about to go out, with what the occupancy rules need to
 * know of it. Males carry their sire facts; females their breeding state.
 *
 * `nursing` is what the link to her mother says: true at foot, false weaned, null when no mother is
 * on record (a calf bought or loaded on her own), which never counts as being at foot.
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
        public ?bool $nursing,
        public ?SireFacts $sire = null,
        public ?int $categoryId = null,
        public ?string $categoryCode = null,
        public ?int $subcategoryId = null,
        public ?string $subcategoryCode = null,
        /** Latest weight on record, in kg. */
        public ?float $weight = null,
    ) {
    }

    /** The same animal with the pregnancy a tacto about to be recorded will give her. */
    public function withPregnancy(bool $pregnant): self
    {
        return new self(...['pregnant' => $pregnant] + get_object_vars($this));
    }
}
