<?php

declare(strict_types=1);

namespace App\Application\UseCases\Paddocks;

use App\Core\Entities\PaddockEntity;
use App\Core\Enums\PaddockKind;
use App\Core\Interfaces\IPaddockCoverRepository;
use App\Core\Interfaces\IPaddockEnvironmentRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IPaddockWaterloggingRepository;
use App\Core\Interfaces\IPaddockWaterTableRepository;
use App\Core\Interfaces\IPaddockWaterTableSalinityRepository;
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
        private readonly IPaddockCoverRepository $covers,
        private readonly IPaddockEnvironmentRepository $environments,
        private readonly IPaddockWaterloggingRepository $waterloggings,
        private readonly IPaddockWaterTableRepository $waterTable,
        private readonly IPaddockWaterTableSalinityRepository $salinities,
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
        $covers = $this->covers->currentByPaddock($companyId);
        $environments = $this->environments->byPaddock($companyId);
        $waterloggings = $this->waterloggings->byPaddock($companyId);
        $waterTable = $this->waterTable->lastTwoByPaddock($companyId);
        $salinities = $this->salinities->lastByPaddock($companyId);
        $paddocks = $this->paddocks->findAll($companyId, onlyActive: true);
        // An empty batch has nothing to graze: it is not "a batch without a paddock", but it can be brought into one.
        $loose = $this->paddocks->batchesWithoutPaddock($companyId);
        [$here, $away] = $this->servingBulls($byPaddock, $loose, $paddocks, $companyId);

        $rows = array_map(
            fn (PaddockEntity $paddock) => new PaddockOccupancy(
                $paddock,
                $byPaddock[$paddock->id] ?? [],
                $lastLeft[$paddock->id] ?? null,
                $this->serviceIn($paddock->id, $companyId),
                $this->femaleHeads($byPaddock[$paddock->id] ?? [], $companyId),
                $categoryWeights[$paddock->id] ?? [],
                $here[$paddock->id] ?? [],
                $away[$paddock->id] ?? [],
                $paddock->kind === PaddockKind::PASTURE ? $covers[$paddock->id] ?? null : null,
                $paddock->kind === PaddockKind::PASTURE ? $environments[$paddock->id] ?? [] : [],
                $paddock->kind === PaddockKind::PASTURE ? $waterloggings[$paddock->id] ?? [] : [],
                $paddock->kind === PaddockKind::PASTURE ? $waterTable[$paddock->id] ?? [] : [],
                $paddock->kind === PaddockKind::PASTURE ? $salinities[$paddock->id] ?? null : null,
            ),
            $paddocks,
        );

        return [
            'paddocks' => $rows,
            'without_paddock' => array_values(array_filter($loose, static fn (PaddockBatch $batch): bool => $batch->heads > 0)),
            'empty_without_paddock' => array_values(array_filter($loose, static fn (PaddockBatch $batch): bool => $batch->heads === 0)),
        ];
    }

    /**
     * Bulls serving in a paddock other than their batch's: counted where they are and taken off where
     * their batch is. They never change batch. A bull whose batch is in no paddock is only added where
     * he serves; one serving in the same paddock as his batch changes nothing.
     *
     * @param array<int, list<PaddockOccupant>> $byPaddock
     * @param list<PaddockBatch> $loose
     * @param list<PaddockEntity> $paddocks
     * @return array{0: array<int, list<array<string, mixed>>>, 1: array<int, list<array<string, mixed>>>}
     */
    private function servingBulls(array $byPaddock, array $loose, array $paddocks, int $companyId): array
    {
        $batchPaddock = [];
        $batchName = [];
        foreach ($byPaddock as $paddockId => $occupants) {
            foreach ($occupants as $occupant) {
                $batchPaddock[$occupant->batch->id] = $paddockId;
                $batchName[$occupant->batch->id] = $occupant->batch->name;
            }
        }
        foreach ($loose as $batch) {
            $batchName[$batch->id] = $batch->name;
        }
        $paddockName = [];
        foreach ($paddocks as $paddock) {
            $paddockName[$paddock->id] = $paddock->name;
        }

        $here = [];
        $away = [];
        foreach ($this->places->servingBulls($companyId) as $bull) {
            $own = $bull['batch_id'] !== null ? ($batchPaddock[$bull['batch_id']] ?? null) : null;
            if ($own === $bull['paddock_id']) {
                continue;
            }
            $base = array_intersect_key($bull, array_flip(['caravan_id', 'tag', 'order_id', 'code', 'batch_id']));
            $here[$bull['paddock_id']][] = $base + [
                'batch_name' => $bull['batch_id'] !== null ? ($batchName[$bull['batch_id']] ?? null) : null,
                'since' => $bull['since'],
            ];
            if ($own !== null) {
                $away[$own][] = $base + ['paddock_id' => $bull['paddock_id'], 'paddock_name' => $paddockName[$bull['paddock_id']] ?? null];
            }
        }

        return [$here, $away];
    }

    /**
     * The service running in the paddock (P18); with several (a juntada) the first that arrived, and
     * the others in `together`.
     *
     * @return array{order_id: int, code: string, ended_on: ?string, together: list<array{order_id: int, code: string, ended_on: ?string}>}|null
     */
    private function serviceIn(int $paddockId, int $companyId): ?array
    {
        $services = [];
        foreach ($this->places->ordersInPaddock($paddockId, $companyId) as $orderId) {
            $order = $this->orders->findById($orderId, $companyId);
            if ($order !== null) {
                // Its service ended with the bulls still here: told apart, the paddock is not "in service".
                $services[] = ['order_id' => $orderId, 'code' => $order->getCode(), 'ended_on' => $order->getBullsLeftAlone()['ended_on'] ?? null];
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
