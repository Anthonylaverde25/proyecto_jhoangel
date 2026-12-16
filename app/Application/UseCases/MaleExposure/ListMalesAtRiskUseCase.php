<?php

declare(strict_types=1);

namespace App\Application\UseCases\MaleExposure;

use App\Core\Enums\MaleExposureStatus;
use App\Core\Interfaces\IMaleServiceAgeRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Interfaces\IServicePlaceReader;
use App\Core\Services\MaleExposurePolicy;
use App\Core\Services\PaddockOccupancyPolicy;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\Place\PlaceBatch;

/**
 * The males that are not castrated and live today with females they could get pregnant: those of
 * service age, those about to reach it and those whose age nobody recorded. Read from where the
 * batches are now, so it finds the calf that simply grew there, which no movement reveals.
 *
 * Together means the same paddock, or the same batch when it is in none. A pending for the rancher
 * to castrate, separate or leave: nothing is blocked and nothing is written. One flat row per male.
 */
final class ListMalesAtRiskUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IServicePlaceReader $animals,
        private readonly IServiceOrderRepository $orders,
        private readonly IMaleServiceAgeRepository $serviceAges,
        private readonly MaleExposurePolicy $exposure,
        private readonly PaddockOccupancyPolicy $occupancy,
    ) {
    }

    /**
     * @return list<array{
     *     caravan_id: int, identification: string, category: ?string, status: string,
     *     birth_date: ?string, age_months: ?int, serves_from: ?string, service_age_months: int,
     *     batch_id: int, batch_name: string, paddock_id: ?int, paddock_name: ?string,
     *     females: int, female_batches: list<array{id: int, name: string, females: int}>
     * }>
     */
    public function __invoke(int $companyId, string $today, ?int $batchId = null, ?int $paddockId = null): array
    {
        $places = $this->places($companyId);
        if ($paddockId !== null) {
            $places = array_filter($places, static fn (array $p): bool => $p['paddock_id'] === $paddockId);
        }
        if ($batchId !== null) {
            $places = array_filter($places, static fn (array $p): bool => isset($p['batches'][$batchId]));
        }
        $batchIds = array_merge(...array_map(static fn (array $p): array => array_keys($p['batches']), array_values($places)));
        $animals = $this->animals->animalsOf($batchIds, $companyId);
        $age = $this->serviceAges->forCompany($companyId);
        $onService = array_map(static fn (array $row): int => (int) $row['caravan_id'], $this->orders->findBullsInActiveOrders($companyId));

        $rows = [];
        foreach ($places as $place) {
            $femaleBatches = $this->femaleBatches($place['batches'], $animals);
            if ($femaleBatches === []) {
                continue;
            }
            foreach ($place['batches'] as $id => $batch) {
                if ($batchId !== null && $id !== $batchId) {
                    continue;
                }
                foreach ($animals[$id] ?? [] as $animal) {
                    $status = $animal->sire === null || in_array($animal->id, $onService, true)
                        ? null
                        : $this->exposure->status($animal->sire, $age, $today);
                    if ($status === null) {
                        continue;
                    }
                    $birth = $animal->sire->birthDate;
                    $rows[] = [
                        'caravan_id' => $animal->id,
                        'identification' => $animal->tag,
                        'category' => $animal->sire->categoryName,
                        'status' => $status->value,
                        'birth_date' => $birth,
                        'age_months' => $birth !== null ? $this->exposure->ageInMonths($birth, $today) : null,
                        'serves_from' => $birth !== null ? $this->exposure->reaches($birth, $age->months) : null,
                        'service_age_months' => $age->months,
                        'batch_id' => $id,
                        'batch_name' => $batch->name,
                        'paddock_id' => $place['paddock_id'],
                        'paddock_name' => $place['paddock_name'],
                        'females' => array_sum(array_column($femaleBatches, 'females')),
                        'female_batches' => $femaleBatches,
                    ];
                }
            }
        }

        $order = array_flip(array_column(MaleExposureStatus::cases(), 'value'));
        usort($rows, static fn (array $a, array $b): int => [$order[$a['status']], $a['identification']] <=> [$order[$b['status']], $b['identification']]);

        return $rows;
    }

    /**
     * Who is with whom today: the batches of each occupied paddock, and each batch in none on its own.
     *
     * @return list<array{paddock_id: ?int, paddock_name: ?string, batches: array<int, PaddockBatch>}>
     */
    private function places(int $companyId): array
    {
        $names = [];
        foreach ($this->paddocks->findAll($companyId) as $paddock) {
            $names[(int) $paddock->id] = $paddock->name;
        }

        $places = [];
        foreach ($this->paddocks->occupants($companyId) as $occupant) {
            if (!$occupant->batch->canOccupyAPaddock()) {
                continue;
            }
            $places[$occupant->paddockId] ??= ['paddock_id' => $occupant->paddockId, 'paddock_name' => $names[$occupant->paddockId] ?? null, 'batches' => []];
            $places[$occupant->paddockId]['batches'][$occupant->batch->id] = $occupant->batch;
        }
        $places = array_values($places);
        foreach ($this->paddocks->batchesWithoutPaddock($companyId) as $batch) {
            $places[] = ['paddock_id' => null, 'paddock_name' => null, 'batches' => [$batch->id => $batch]];
        }

        return $places;
    }

    /**
     * @param array<int, PaddockBatch> $batches
     * @param array<int, list<PlaceAnimal>> $animals
     * @return list<array{id: int, name: string, females: int}>
     */
    private function femaleBatches(array $batches, array $animals): array
    {
        $result = [];
        foreach ($batches as $id => $batch) {
            // Only who is exposable matters here: what the batch is for changes nothing.
            $females = count($this->occupancy->exposableFemales(
                new PlaceBatch($id, $batch->name, false, false, true, true, null, $animals[$id] ?? [])
            ));
            if ($females > 0) {
                $result[] = ['id' => $id, 'name' => $batch->name, 'females' => $females];
            }
        }

        return $result;
    }
}
