<?php

declare(strict_types=1);

namespace App\Application\UseCases\Caravans;

use App\Application\Services\CalfBreedResolver;
use App\Application\Services\Paternity\PaternityCandidates;
use App\Core\Enums\BreedSource;
use App\Core\Interfaces\IBreedCompositionRepository;
use App\Core\Interfaces\IPaternityRepository;

/**
 * Recalculates calves born here when something they inherit changes (D6): a sire confirmed, the
 * breed of a declared animal corrected, or the breed of an outside semen sire corrected (DU6).
 * The composition of every one is recalculated (it is the real one); the breed only of those not
 * chosen by hand. Their descendants follow, and so do the calves still without a confirmed sire
 * that have a recalculated animal, or the semen, among their possible sires (D5). It uses the
 * current threshold: a new calculation for a new fact (D14).
 */
final class RecalculateBreedCompositionUseCase
{
    public function __construct(
        private readonly IBreedCompositionRepository $compositions,
        private readonly CalfBreedResolver $resolver,
        private readonly IPaternityRepository $paternity,
        private readonly PaternityCandidates $candidates,
    ) {
    }

    /**
     * These calves and all that descends from them.
     *
     * @param list<int> $calfIds
     * @return int how many animals were recalculated
     */
    public function __invoke(array $calfIds, int $companyId): int
    {
        $pending = null;
        $all = [];
        $frontier = $this->bornHere($calfIds);
        while ($frontier !== []) {
            foreach ($frontier as $id) {
                $all[$id] = true;
            }
            $pending ??= $this->pendingCalves($companyId);
            $next = array_merge(
                $this->compositions->childrenOf($frontier),
                $this->pendingWithCandidate($pending, caravanIds: $frontier)
            );
            $frontier = array_values(array_filter(array_unique($next), static fn (int $id): bool => !isset($all[$id])));
        }

        return $this->recalculate(array_keys($all), $companyId);
    }

    /** After correcting the breed of an animal that was not born here (3.4): what it passes on changed. */
    public function afterBreedCorrection(int $caravanId, int $companyId): int
    {
        $start = array_merge(
            $this->compositions->childrenOf([$caravanId]),
            $this->pendingWithCandidate($this->pendingCalves($companyId), caravanIds: [$caravanId])
        );

        return ($this)(array_values(array_unique($start)), $companyId);
    }

    /** After correcting the breed of an outside semen sire (3.7, DU6). */
    public function afterSemenSireCorrection(int $semenSireId, int $companyId): int
    {
        $start = array_merge(
            $this->compositions->childrenOfSemenSire($semenSireId),
            $this->pendingWithCandidate($this->pendingCalves($companyId), semenSireId: $semenSireId)
        );

        return ($this)(array_values(array_unique($start)), $companyId);
    }

    /**
     * Parents before their calves: by birth date, then by id.
     *
     * @param list<int> $calfIds
     */
    private function recalculate(array $calfIds, int $companyId): int
    {
        $states = $this->compositions->breedStates($calfIds);
        $ordered = array_keys($states);
        usort($ordered, static fn (int $a, int $b): int => [$states[$a]['birth_date'], $a] <=> [$states[$b]['birth_date'], $b]);

        foreach ($ordered as $calfId) {
            $proposal = $this->resolver->forCalves([$calfId], $companyId)[$calfId] ?? null;
            if ($proposal === null) {
                continue;
            }
            $state = $states[$calfId];
            if ($state['source'] === BreedSource::MANUAL) {
                $this->compositions->save($calfId, $state['breed_id'], BreedSource::MANUAL, $proposal->composition);
            } else {
                $this->compositions->save($calfId, $proposal->breedId, BreedSource::CALCULATED, $proposal->composition);
            }
        }

        return count($ordered);
    }

    /**
     * @param list<int> $caravanIds
     * @return list<int>
     */
    private function bornHere(array $caravanIds): array
    {
        $states = $this->compositions->breedStates($caravanIds);

        return array_values(array_map('intval', array_keys(array_filter($states, static fn (array $s): bool => $s['born_here']))));
    }

    /**
     * Calves of the company without a confirmed sire, with their possible sires.
     *
     * @return list<array<string, mixed>>
     */
    private function pendingCalves(int $companyId): array
    {
        return $this->candidates->attach($this->paternity->findCalves($companyId), $companyId);
    }

    /**
     * @param list<array<string, mixed>> $pending
     * @param list<int> $caravanIds
     * @return list<int>
     */
    private function pendingWithCandidate(array $pending, array $caravanIds = [], ?int $semenSireId = null): array
    {
        $ids = [];
        foreach ($pending as $calf) {
            foreach ($calf['candidates'] as $candidate) {
                $byBull = $candidate['id'] !== null && in_array((int) $candidate['id'], $caravanIds, true);
                $bySemen = $semenSireId !== null && $candidate['semen_sire_id'] === $semenSireId;
                if ($byBull || $bySemen) {
                    $ids[] = (int) $calf['calf_id'];
                    break;
                }
            }
        }

        return $ids;
    }
}
