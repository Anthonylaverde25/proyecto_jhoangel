<?php

declare(strict_types=1);

namespace App\Core\Services;

use App\Core\Enums\CalfBreedMissingReason;
use App\Core\ValueObjects\BreedComposition;
use App\Core\ValueObjects\BreedPurityThreshold;
use App\Core\ValueObjects\CalfBreedProposal;

/**
 * The breed of a calf from its parents (1.1, 3.1): half the sire's composition and half the dam's.
 * If one known breed reaches the company's purity threshold, the calf is that breed; if not, it is
 * Cruza. A synthetic breed counts as one (D3), so forming it from its origins gives Cruza.
 */
final class CalfBreedProposer
{
    /**
     * @param BreedComposition|null $dam null when the dam has no breed
     * @param list<BreedComposition|null> $sires the known sire, or every possible sire of the
     *        service when it is not confirmed (D5); null for a sire without breed
     * @param int|null $crossbredBreedId the catalog's "Cruza"
     */
    public function propose(?BreedComposition $dam, array $sires, BreedPurityThreshold $threshold, ?int $crossbredBreedId): CalfBreedProposal
    {
        if ($dam === null) {
            return CalfBreedProposal::missing(CalfBreedMissingReason::DAM_WITHOUT_BREED);
        }
        if ($sires === []) {
            return CalfBreedProposal::missing(CalfBreedMissingReason::NO_SIRE);
        }

        $sire = $this->sameComposition($sires);
        if ($sire === null) {
            return CalfBreedProposal::missing(count($sires) === 1
                ? CalfBreedMissingReason::SIRE_WITHOUT_BREED
                : CalfBreedMissingReason::SIRE_PENDING);
        }

        $declared = $this->declare(BreedComposition::offspringOf($sire, $dam), $threshold, $crossbredBreedId);

        return new CalfBreedProposal($declared->composition, $declared->breedId, $declared->byThreshold, $declared->reason, $sire);
    }

    /**
     * The breed a composition is declared as: the dominant known breed if it reaches the
     * threshold, otherwise Cruza.
     */
    public function declare(BreedComposition $composition, BreedPurityThreshold $threshold, ?int $crossbredBreedId): CalfBreedProposal
    {
        $dominant = $composition->dominant();
        if ($dominant !== null && $threshold->isReachedBy($dominant['share'])) {
            return new CalfBreedProposal($composition, $dominant['breed_id'], $dominant['share'] < BreedComposition::WHOLE);
        }
        if ($crossbredBreedId === null) {
            return new CalfBreedProposal($composition, null, false, CalfBreedMissingReason::NO_CROSSBRED_BREED);
        }

        return new CalfBreedProposal($composition, $crossbredBreedId);
    }

    /**
     * The composition every possible sire shares, or null when one has no breed or they differ.
     *
     * @param list<BreedComposition|null> $sires
     */
    private function sameComposition(array $sires): ?BreedComposition
    {
        $first = $sires[0];
        if ($first === null) {
            return null;
        }
        foreach ($sires as $sire) {
            if ($sire === null || !$sire->equals($first)) {
                return null;
            }
        }

        return $first;
    }
}
