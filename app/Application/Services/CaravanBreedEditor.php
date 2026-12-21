<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\UseCases\Caravans\RecalculateBreedCompositionUseCase;
use App\Core\Enums\BreedSource;
use App\Core\Exceptions\DomainException;
use App\Core\Interfaces\IBreedCompositionRepository;
use App\Core\ValueObjects\BreedComposition;
use App\Core\ValueObjects\CalfBreedProposal;

/**
 * Changing the breed of an animal by hand (3.4). Born here (D15): the declared breed changes and
 * becomes "chosen by hand", the real composition stays (D4), so nothing it passes on changes.
 * Not born here: it is a correction of what was declared, its composition follows the new breed
 * (D2) and its descendants are recalculated (D6).
 */
final class CaravanBreedEditor
{
    public function __construct(
        private readonly IBreedCompositionRepository $compositions,
        private readonly RecalculateBreedCompositionUseCase $recalculate,
        private readonly CalfBreedResolver $resolver,
    ) {
    }

    /**
     * What the animal is before the change: read it before saving the new breed.
     *
     * @return array{breed_id: int|null, composition: BreedComposition|null}
     */
    public function snapshot(int $caravanId): array
    {
        return [
            'breed_id' => $this->compositions->breedStates([$caravanId])[$caravanId]['breed_id'] ?? null,
            'composition' => $this->compositions->forCaravans([$caravanId])[$caravanId] ?? null,
        ];
    }

    /**
     * @param array{breed_id: int|null, composition: BreedComposition|null} $before
     */
    public function afterBreedSaved(int $caravanId, int $companyId, array $before): void
    {
        $state = $this->compositions->breedStates([$caravanId])[$caravanId] ?? null;
        if ($state === null || $state['breed_id'] === $before['breed_id']) {
            return;
        }

        if ($state['born_here']) {
            $this->compositions->save($caravanId, $state['breed_id'], BreedSource::MANUAL, $before['composition']);

            return;
        }

        $this->compositions->save($caravanId, $state['breed_id'], BreedSource::DECLARED, null);
        $this->recalculate->afterBreedCorrection($caravanId, $companyId);
    }

    /**
     * "Volver a la propuesta": the breed recalculated with the current threshold, as calculated.
     *
     * @throws DomainException for an animal not born here: it has no parents to propose from
     */
    public function revertToProposal(int $caravanId, int $companyId): CalfBreedProposal
    {
        $state = $this->compositions->breedStates([$caravanId])[$caravanId] ?? null;
        if ($state === null || $state['company_id'] !== $companyId) {
            throw new DomainException('El animal no existe.');
        }
        if (!$state['born_here']) {
            throw new DomainException('Sólo un animal nacido en el campo tiene una raza propuesta por sus padres.');
        }

        $proposal = $this->resolver->forCalves([$caravanId], $companyId)[$caravanId];
        $this->compositions->save($caravanId, $proposal->breedId, BreedSource::CALCULATED, $proposal->composition);

        return $proposal;
    }
}
