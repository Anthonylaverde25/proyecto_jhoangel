<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Application\Services\Paternity\PaternityCandidates;
use App\Core\Interfaces\IBreedCompositionRepository;
use App\Core\Interfaces\IBreedPurityThresholdRepository;
use App\Core\Interfaces\IPaternityRepository;
use App\Core\Services\CalfBreedProposer;
use App\Core\ValueObjects\BreedComposition;
use App\Core\ValueObjects\CalfBreedProposal;

/**
 * The breed proposal of calves (3.1, 3.2): with the dam and the sire, bull or semen; or, without a
 * confirmed sire, with every possible sire of the service (D5), the same candidates the paternity
 * screen offers. Always with the company's current purity threshold (D14).
 */
final class CalfBreedResolver
{
    public function __construct(
        private readonly IBreedCompositionRepository $compositions,
        private readonly IBreedPurityThresholdRepository $thresholds,
        private readonly IPaternityRepository $paternity,
        private readonly PaternityCandidates $candidates,
        private readonly CalfBreedProposer $proposer,
    ) {
    }

    /**
     * Calves already registered, from their lineage.
     *
     * @param list<int> $calfIds
     * @return array<int, CalfBreedProposal> by calf id
     */
    public function forCalves(array $calfIds, int $companyId): array
    {
        if ($calfIds === []) {
            return [];
        }
        $rows = $this->candidates->attach($this->paternity->findCalves($companyId, calfIds: array_values($calfIds)), $companyId);

        $parents = [];
        foreach ($rows as $row) {
            $parents[(int) $row['calf_id']] = $this->parentsOf($row);
        }

        return $this->propose($parents, $companyId);
    }

    /**
     * Calves about to be registered (the birth grid, a PAR-01, the AI preview): a sire given on the
     * row wins; without one, the confirmed sire of the gestation or its possible sires.
     *
     * @param array<string|int, array{mother_id: int, father_id?: int|null, semen_sire_id?: int|null}> $births
     * @return array<string|int, CalfBreedProposal> by the same keys
     */
    public function forBirths(array $births, int $companyId, string $birthDate): array
    {
        if ($births === []) {
            return [];
        }
        $motherIds = array_values(array_unique(array_map(static fn (array $b): int => (int) $b['mother_id'], $births)));
        $expected = $this->paternity->findExpectedCalves($companyId, $motherIds, $birthDate);
        $needCandidates = array_values(array_filter($expected, static fn (array $row): bool => $row['father_id'] === null && $row['semen_sire_id'] === null));
        $withCandidates = [];
        foreach ($this->candidates->attach($needCandidates, $companyId) as $row) {
            $withCandidates[(int) $row['mother_id']] = $row;
        }

        $parents = [];
        foreach ($births as $key => $birth) {
            $motherId = (int) $birth['mother_id'];
            $fatherId = isset($birth['father_id']) ? (int) $birth['father_id'] : null;
            $semenSireId = isset($birth['semen_sire_id']) ? (int) $birth['semen_sire_id'] : null;
            if ($fatherId !== null || $semenSireId !== null) {
                $parents[$key] = ['mother_id' => $motherId, 'sires' => [['caravan' => $fatherId, 'semen' => $semenSireId]]];
                continue;
            }
            $row = $withCandidates[$motherId] ?? $expected[$motherId] ?? ['mother_id' => $motherId, 'father_id' => null, 'semen_sire_id' => null, 'candidates' => []];
            $parents[$key] = $this->parentsOf($row);
        }

        return $this->propose($parents, $companyId);
    }

    /**
     * @param array<string, mixed> $row a findCalves / findExpectedCalves row, with candidates when pending
     * @return array{mother_id: int, sires: list<array{caravan: int|null, semen: int|null}>}
     */
    private function parentsOf(array $row): array
    {
        if ($row['father_id'] !== null || $row['semen_sire_id'] !== null) {
            return ['mother_id' => (int) $row['mother_id'], 'sires' => [['caravan' => $row['father_id'], 'semen' => $row['semen_sire_id']]]];
        }

        $sires = array_map(static fn (array $c): array => [
            'caravan' => $c['id'] !== null ? (int) $c['id'] : null,
            'semen' => $c['semen_sire_id'] !== null ? (int) $c['semen_sire_id'] : null,
        ], $row['candidates'] ?? []);

        return ['mother_id' => (int) $row['mother_id'], 'sires' => $sires];
    }

    /**
     * @param array<string|int, array{mother_id: int, sires: list<array{caravan: int|null, semen: int|null}>}> $parents
     * @return array<string|int, CalfBreedProposal>
     */
    private function propose(array $parents, int $companyId): array
    {
        $caravanIds = [];
        $semenIds = [];
        foreach ($parents as $p) {
            $caravanIds[] = $p['mother_id'];
            foreach ($p['sires'] as $sire) {
                if ($sire['caravan'] !== null) {
                    $caravanIds[] = $sire['caravan'];
                } elseif ($sire['semen'] !== null) {
                    $semenIds[] = $sire['semen'];
                }
            }
        }
        $animals = $this->compositions->forCaravans($caravanIds);
        $semen = $this->compositions->forSemenSires($semenIds);
        $threshold = $this->thresholds->forCompany($companyId);
        $crossbredBreedId = $this->compositions->crossbredBreedId();

        $proposals = [];
        foreach ($parents as $key => $p) {
            $sires = array_map(
                static fn (array $s): ?BreedComposition => $s['caravan'] !== null ? ($animals[$s['caravan']] ?? null) : ($semen[$s['semen']] ?? null),
                $p['sires']
            );
            $proposals[$key] = $this->proposer->propose($animals[$p['mother_id']] ?? null, $sires, $threshold, $crossbredBreedId);
        }

        return $proposals;
    }
}
