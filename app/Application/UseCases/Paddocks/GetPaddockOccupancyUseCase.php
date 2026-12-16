<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockEntity;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockOccupancy;
use App\Core\ValueObjects\PaddockOccupant;

/**
 * Every active paddock today: its batches, heads and kg, and how many days it is occupied or resting;
 * plus the own batches that are in no paddock (each one its own space).
 */
final class GetPaddockOccupancyUseCase
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServiceOrderRepository $orders,
    ) {
    }

    /** @return array{paddocks: list<PaddockOccupancy>, without_paddock: list<PaddockBatch>, empty_without_paddock: list<PaddockBatch>} */
    public function __invoke(int $companyId): array
    {
        $byPaddock = [];
        foreach ($this->paddocks->occupants($companyId) as $occupant) {
            $byPaddock[$occupant->paddockId][] = $occupant;
        }
        $lastLeft = $this->paddocks->lastLeftOnByPaddock($companyId);
        $categoryWeights = $this->paddocks->categoryWeightsByPaddock($companyId);

        $rows = array_map(
            fn (PaddockEntity $paddock) => new PaddockOccupancy(
                $paddock,
                $byPaddock[$paddock->id] ?? [],
                $lastLeft[$paddock->id] ?? null,
                $this->serviceIn($paddock->id, $companyId),
                $this->femaleHeads($byPaddock[$paddock->id] ?? [], $companyId),
                $categoryWeights[$paddock->id] ?? [],
            ),
            $this->paddocks->findAll($companyId, onlyActive: true),
        );

        // An empty batch has nothing to graze: it is not "a batch without a paddock", but it can be brought into one.
        $loose = $this->paddocks->batchesWithoutPaddock($companyId);

        return [
            'paddocks' => $rows,
            'without_paddock' => array_values(array_filter($loose, static fn (PaddockBatch $batch): bool => $batch->heads > 0)),
            'empty_without_paddock' => array_values(array_filter($loose, static fn (PaddockBatch $batch): bool => $batch->heads === 0)),
        ];
    }

    /**
     * The service running in the paddock (P18); with several (a juntada) the first that arrived, and
     * the others in `together`.
     *
     * @return array{order_id: int, code: string, together: list<array{order_id: int, code: string}>}|null
     */
    private function serviceIn(int $paddockId, int $companyId): ?array
    {
        $services = [];
        foreach ($this->places->ordersInPaddock($paddockId, $companyId) as $orderId) {
            $order = $this->orders->findById($orderId, $companyId);
            if ($order !== null) {
                $services[] = ['order_id' => $orderId, 'code' => $order->getCode()];
            }
        }
        if ($services === []) {
            return null;
        }

        return $services[0] + ['together' => array_slice($services, 1)];
    }

    /**
     * @param list<PaddockOccupant> $occupants
     * @return array<int, int>
     */
    private function femaleHeads(array $occupants, int $companyId): array
    {
        $heads = [];
        foreach ($occupants as $occupant) {
            $heads[$occupant->batch->id] = count($this->places->femaleIdsInBatch($occupant->batch->id, $companyId));
        }

        return $heads;
    }
}
