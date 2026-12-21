<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\PaddockOccupancyPolicy;

/**
 * Unplanned crossing (P13/P16, option B): a movement left fertile bulls that belong to no order
 * in a paddock with females a bull can get pregnant. The movement already happened, so nothing
 * stops it: an incident is raised without an order, with the bulls, batches and day, for the user
 * to register it as a service or to say they were already separated. No order is created on its own.
 */
final class UnplannedCrossingDetector
{
    public function __construct(
        private readonly IPaddockRepository $paddocks,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderIncidentRepository $incidents,
        private readonly PlaceBatchReader $placeBatches,
        private readonly PaddockOccupancyPolicy $policy,
    ) {
    }

    /**
     * Females that meet the bulls an ended service left in the paddock: the same crossing, told with
     * that order, so the user registers a new service with them or says they were separated.
     */
    public function checkLoneBulls(int $orderId, int $paddockId, string $date, int $companyId, ?int $userId): void
    {
        if ($this->incidents->openInPaddock($companyId, $paddockId, ServiceOrderIncidentType::UNPLANNED_CROSSING) !== null) {
            return;
        }
        $order = $this->orders->findById($orderId, $companyId);
        $endedOn = $order?->getBullsLeftAlone()['ended_on'] ?? null;
        if ($order === null || $endedOn === null) {
            return;
        }
        $batchIds = [];
        foreach ($this->paddocks->batchesIn($paddockId, $companyId) as $batch) {
            if ($batch->canOccupyAPaddock()) {
                $batchIds[] = $batch->id;
            }
        }
        $femaleBatches = [];
        $femaleCount = 0;
        foreach ($batchIds === [] ? [] : $this->placeBatches->read($batchIds, [], $companyId) as $batch) {
            $females = $this->policy->exposableFemales($batch);
            if ($females !== []) {
                $femaleCount += count($females);
                $femaleBatches[] = ['id' => $batch->id, 'name' => $batch->name, 'female_ids' => array_column($females, 'id')];
            }
        }
        $bulls = [];
        foreach ($order->getMaleDetails() as $male) {
            if (($male['status'] ?? 'ACTIVE') === 'ACTIVE') {
                $bulls[] = ['id' => (int) $male['male_caravan_id'], 'tag' => (string) ($male['identification'] ?? $male['male_caravan_id'])];
            }
        }
        if ($bulls === [] || $femaleBatches === []) {
            return;
        }

        $paddock = $this->paddocks->findById($paddockId, $companyId)?->name ?? "#{$paddockId}";
        $vientres = $femaleCount === 1 ? '1 vientre' : "{$femaleCount} vientres";
        $this->incidents->raise(
            $companyId,
            null,
            null,
            ServiceOrderIncidentType::UNPLANNED_CROSSING,
            'Desde el ' . date('d/m/Y', (int) strtotime($date)) . " en {$paddock} están los toros de {$order->getCode()} ("
                . implode(', ', array_column($bulls, 'tag')) . '), cuyo servicio terminó el ' . date('d/m/Y', (int) strtotime($endedOn))
                . ", junto a {$vientres} de " . implode(', ', array_column($femaleBatches, 'name'))
                . '. Si es un servicio nuevo, registralo con esos toros; si no, separalos.',
            [
                'date' => $date,
                'bull_ids' => array_column($bulls, 'id'),
                'bull_tags' => array_column($bulls, 'tag'),
                'female_batches' => $femaleBatches,
                'lone_order_id' => $orderId,
                'lone_order_code' => $order->getCode(),
            ],
            $userId,
            $paddockId
        );
    }

    /** Call after a movement into the paddock, inside the same transaction. */
    public function check(int $paddockId, string $date, int $companyId, ?int $userId): void
    {
        // Bulls of an order here are a service (P6 handles who joins it), not a crossing.
        if ($this->places->orderInPaddock($paddockId, $companyId) !== null
            || $this->incidents->openInPaddock($companyId, $paddockId, ServiceOrderIncidentType::UNPLANNED_CROSSING) !== null) {
            return;
        }

        $batchIds = [];
        foreach ($this->paddocks->batchesIn($paddockId, $companyId) as $batch) {
            if ($batch->canOccupyAPaddock()) {
                $batchIds[] = $batch->id;
            }
        }
        if (count($batchIds) === 0) {
            return;
        }

        $busyBulls = array_map(static fn (array $row): int => (int) $row['caravan_id'], $this->orders->findBullsInActiveOrders($companyId));
        $bulls = [];
        $maleBatches = [];
        $femaleBatches = [];
        $femaleCount = 0;
        foreach ($this->placeBatches->read($batchIds, [], $companyId) as $batch) {
            $males = $this->policy->fertileMales($batch, $date, $busyBulls);
            if ($males !== []) {
                array_push($bulls, ...$males);
                $maleBatches[] = ['id' => $batch->id, 'name' => $batch->name];
            }
            $females = $this->policy->exposableFemales($batch);
            if ($females !== []) {
                $femaleCount += count($females);
                $femaleBatches[] = ['id' => $batch->id, 'name' => $batch->name, 'female_ids' => array_column($females, 'id')];
            }
        }
        if ($bulls === [] || $femaleBatches === []) {
            return;
        }

        $paddock = $this->paddocks->findById($paddockId, $companyId)?->name ?? "#{$paddockId}";
        $tags = implode(', ', array_column($bulls, 'tag'));
        $where = implode(', ', array_column($femaleBatches, 'name'));
        $vientres = $femaleCount === 1 ? '1 vientre' : "{$femaleCount} vientres";

        $this->incidents->raise(
            $companyId,
            null,
            null,
            ServiceOrderIncidentType::UNPLANNED_CROSSING,
            "Desde el " . date('d/m/Y', (int) strtotime($date)) . " en {$paddock} hay machos enteros sin orden de servicio ({$tags}) junto a {$vientres} de {$where}.",
            [
                'date' => $date,
                'bull_ids' => array_column($bulls, 'id'),
                'bull_tags' => array_column($bulls, 'tag'),
                'male_batches' => $maleBatches,
                'female_batches' => $femaleBatches,
            ],
            $userId,
            $paddockId
        );
    }
}
