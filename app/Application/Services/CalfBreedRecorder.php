<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\BreedSource;
use App\Core\Interfaces\IBreedCompositionRepository;
use App\Core\ValueObjects\CalfBreedProposal;

/**
 * Saves the breed of a calf just born (3.2). The breed that came with the calving decides where it
 * comes from (D7): empty or equal to the proposal → calculated; another → chosen by hand, with the
 * real composition kept anyway (D4). It never blocks (D8).
 */
final class CalfBreedRecorder
{
    public function __construct(
        private readonly CalfBreedResolver $resolver,
        private readonly IBreedCompositionRepository $compositions,
    ) {
    }

    public function recordAtBirth(int $calfId, int $companyId, ?int $givenBreedId): CalfBreedProposal
    {
        $proposal = $this->resolver->forCalves([$calfId], $companyId)[$calfId];

        if ($givenBreedId === null || $givenBreedId === $proposal->breedId) {
            $this->compositions->save($calfId, $proposal->breedId, BreedSource::CALCULATED, $proposal->composition);
        } else {
            $this->compositions->save($calfId, $givenBreedId, BreedSource::MANUAL, $proposal->composition);
        }

        return $proposal;
    }
}
