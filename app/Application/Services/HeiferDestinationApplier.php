<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Enums\HeiferDestination;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\ICaravanRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * Writes what the user said the heifers of a service are for: the answer on the order's batch and
 * in its history and, when they become replacement, their category from that day, with the batch
 * type if all of it fits. Nobody moves. Must run inside the caller's transaction.
 */
final class HeiferDestinationApplier
{
    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly ICaravanRepository $caravans,
        private readonly IBatchRepository $batches,
        private readonly PlaceBatchReader $placeBatches,
        private readonly ReplacementHeifers $replacement,
        private readonly CaravanRecategorizer $recategorizer,
    ) {
    }

    /**
     * The service started, or the batch entered a running one.
     *
     * @param array<int, array{destination: HeiferDestination, caravan_ids: list<int>, batch_name: string, type_changes: bool}> $heifers by batch
     */
    public function apply(int $orderId, array $heifers, string $date, int $companyId, ?int $userId): void
    {
        foreach ($heifers as $batchId => $row) {
            if ($row['destination'] === HeiferDestination::REPLACEMENT) {
                $row['type_changes'] = $this->toReplacement($batchId, $row['caravan_ids'], $date, $companyId, $userId, CategoryChangeSource::SERVICE_ORDER, $orderId);
            }
            $this->places->setHeiferDestination($orderId, $batchId, $companyId, $row['destination']);
            $this->orders->addHistoryNote($orderId, $companyId, $userId, HeiferDestinationReview::sentence($row));
        }
    }

    /**
     * Planned for later: the answer waits for the start.
     *
     * @param array<int, array{destination: HeiferDestination, caravan_ids: list<int>, batch_name: string, type_changes: bool}> $heifers by batch
     */
    public function keep(int $orderId, array $heifers, int $companyId, ?int $userId): void
    {
        $before = $this->places->heiferDestinationsOf($orderId, $companyId);
        foreach ($heifers as $batchId => $row) {
            if (($before[$batchId] ?? null) === $row['destination']) {
                continue;
            }
            $this->places->setHeiferDestination($orderId, $batchId, $companyId, $row['destination']);
            $this->orders->addHistoryNote($orderId, $companyId, $userId, HeiferDestinationReview::sentence($row, true));
        }
    }

    /**
     * @param list<int> $caravanIds
     * @return bool whether the batch took the replacement type
     */
    public function toReplacement(int $batchId, array $caravanIds, string $date, int $companyId, ?int $userId, CategoryChangeSource $source, ?int $sourceId): bool
    {
        ['category_id' => $categoryId, 'subcategory_id' => $subcategoryId] = $this->replacement->category();
        $batch = $this->placeBatches->read([$batchId], [$batchId], $companyId)[0];
        $type = $this->replacement->typeAfter($batch, $caravanIds);

        foreach ($caravanIds as $caravanId) {
            $caravan = $this->caravans->findById($caravanId);
            if ($caravan !== null) {
                $this->recategorizer->reclassify($caravan, $categoryId, $subcategoryId, CategoryChangeCause::MANAGEMENT_DECISION, $date, $source, $sourceId, $userId);
            }
        }
        if ($type !== null) {
            $this->batches->changeType($batchId, $type);
        }

        return $type !== null;
    }
}
