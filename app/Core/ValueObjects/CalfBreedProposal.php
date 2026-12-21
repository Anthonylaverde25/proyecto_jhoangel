<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\CalfBreedMissingReason;

/**
 * The breed the system proposes for a calf: its real composition, the breed it is declared as,
 * whether that breed comes from the company's purity threshold, or why there is none (3.1).
 */
final readonly class CalfBreedProposal
{
    public function __construct(
        public ?BreedComposition $composition,
        public ?int $breedId,
        public bool $byThreshold = false,
        public ?CalfBreedMissingReason $reason = null,
        /** The sire's composition, to order a tie when showing it (D11). */
        public ?BreedComposition $sireComposition = null,
    ) {
    }

    public static function missing(CalfBreedMissingReason $reason): self
    {
        return new self(null, null, false, $reason);
    }
}
