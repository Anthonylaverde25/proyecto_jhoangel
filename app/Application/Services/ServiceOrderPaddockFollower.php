<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceExposureExitReason;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Services\PaddockOccupancyPolicy;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * Keeps a service order where its bulls are when batches change paddock (P21, P22, P6).
 *
 * - Served batches that leave take the bulls with them by default: the order changes place and
 *   the exposure goes on without a break. Only when the user says the bulls stayed, those batches
 *   stop being served and their females' exposure ends (LEFT_PADDOCK).
 * - When one served batch leaves and others stay, only the leaving one stops being served.
 * - A batch that ends up sharing a paddock with an order's bulls joins that order from the day
 *   (natural, non-controlled service only). With two orders there (a juntada) it joins the one its
 *   own bulls came with, or the one the user chose.
 * - Bulls that arrive where another order's bulls are do not merge the orders: the juntada is
 *   recorded on both (ServiceJoining).
 */
final class ServiceOrderPaddockFollower
{
    public function __construct(
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServiceOrderRepository $orders,
        private readonly IPaddockRepository $paddocks,
        private readonly ServiceExposureSynchronizer $synchronizer,
        private readonly IServiceOrderIncidentRepository $incidents,
        private readonly PlaceBatchReader $placeBatches,
        private readonly PaddockOccupancyPolicy $policy,
        private readonly UnplannedCrossingDetector $crossings,
        private readonly PlannedOrderAbsorber $plannedOrders,
        private readonly ServiceJoining $joining,
    ) {
    }

    /**
     * Call after the batches' stays were written, inside the same transaction.
     *
     * @param list<int> $movedBatchIds
     * @param bool|null $bullsGo null: the bulls go when every served batch of their order moved
     * @param list<int> $reviewedBatchIds batches the user already answered for in the move's place review:
     *        they join without the «se sumó sin estar planificado» novedad
     *
     * @param int|null $joinOrderId with several orders' bulls in the paddock, the one a batch without bulls joins
     * @param list<int>|null $bullIdsGoing two services splitting up: the bulls that go with the batches (null: each keeps its own)
     */
    public function afterMove(array $movedBatchIds, ?int $toPaddockId, string $date, int $companyId, ?int $userId, PaddockStaySource $source, ?bool $bullsGo = null, array $reviewedBatchIds = [], ?int $joinOrderId = null, ?array $bullIdsGoing = null): void
    {
        $this->follow($movedBatchIds, $toPaddockId, $date, $companyId, $userId, $source, $bullsGo, $reviewedBatchIds, $joinOrderId, $bullIdsGoing);
        // Females left with another order's bulls part from them when either side moves.
        $this->joining->releaseStranded($date, $companyId, $userId);
    }

    /**
     * @param list<int> $movedBatchIds
     * @param list<int> $reviewedBatchIds
     * @param list<int>|null $bullIdsGoing
     */
    private function follow(array $movedBatchIds, ?int $toPaddockId, string $date, int $companyId, ?int $userId, PaddockStaySource $source, ?bool $bullsGo, array $reviewedBatchIds, ?int $joinOrderId, ?array $bullIdsGoing): void
    {
        $followed = [];
        foreach ($this->ordersServing($movedBatchIds, $companyId) as $orderId) {
            if ($this->leave($orderId, $movedBatchIds, $toPaddockId, $date, $companyId, $userId, $source, $bullsGo, $bullIdsGoing)) {
                $followed[] = $orderId;
            }
        }

        if ($toPaddockId === null) {
            return;
        }

        $orderHere = self::orderToJoin($this->places->ordersInPaddock($toPaddockId, $companyId), $followed, $joinOrderId);
        if ($orderHere === null && $this->places->ordersInPaddock($toPaddockId, $companyId) !== []) {
            return; // several services and no choice: nothing joins (the request asks for it first)
        }
        if ($orderHere === null) {
            // No service here: bulls without an order and females together is a crossing (P13/P16).
            $this->crossings->check($toPaddockId, $date, $companyId, $userId);

            return;
        }

        // Batches that arrived where the bulls are, or that were there when the bulls arrived.
        $candidates = $movedBatchIds;
        if (in_array($orderHere, $followed, true)) {
            foreach ($this->paddocks->batchesIn($toPaddockId, $companyId) as $batch) {
                $candidates[] = $batch->id;
            }
        }
        $candidates = array_values(array_unique($candidates));
        foreach ($candidates as $batchId) {
            $this->join($orderHere, $batchId, $candidates, $date, $companyId, $userId, in_array($batchId, $reviewedBatchIds, true));
        }
    }

    /** @return bool whether the bulls went with the batches */
    /** @param list<int>|null $bullIdsGoing */
    private function leave(int $orderId, array $movedBatchIds, ?int $toPaddockId, string $date, int $companyId, ?int $userId, PaddockStaySource $source, ?bool $bullsGo, ?array $bullIdsGoing = null): bool
    {
        $moving = [];
        $staying = [];
        foreach ($this->places->runningBatchesOf($orderId, $companyId) as $row) {
            if (in_array($row->batchId, $movedBatchIds, true)) {
                $moving[] = $row;
            } else {
                $staying[] = $row;
            }
        }

        $location = $this->places->currentLocationOf($orderId, $companyId);
        if ($location !== null && $location->paddockId === $toPaddockId) {
            return true;
        }

        if ($bullsGo ?? $staying === []) {
            // Leaving a paddock shared with another order's bulls: the two services split up.
            $this->joining->separate($orderId, $date, $companyId, $userId, $bullIdsGoing);
            if ($location !== null) {
                $this->places->closeLocation($location->id, $companyId, $date);
            }
            $this->places->openLocation($orderId, $companyId, $toPaddockId, $date, $source, $userId);
            // Another order's bulls there: a juntada, recorded on both orders.
            $this->joining->record($orderId, $toPaddockId, $date, $companyId, $userId);
            foreach ($staying as $row) {
                $this->stopServing($orderId, $row->id, $row->batchId, $date, $companyId);
            }

            return true;
        }

        foreach ($moving as $row) {
            $this->stopServing($orderId, $row->id, $row->batchId, $date, $companyId);
        }

        return false;
    }

    private function stopServing(int $orderId, int $rowId, int $batchId, string $date, int $companyId): void
    {
        $this->places->stopServing($rowId, $companyId, $date, ServiceExposureExitReason::LEFT_PADDOCK);
        $this->orders->closeExposuresOfBatch($orderId, $batchId, $date, ServiceExposureExitReason::LEFT_PADDOCK);
    }

    /** @param list<int> $joining every batch that may join the order in this operation */
    private function join(int $orderId, int $batchId, array $joining, string $date, int $companyId, ?int $userId, bool $reviewed = false): void
    {
        // Already served (by this order or another one): nothing joins twice (P13 is 2.6).
        if ($this->places->runningOrderServing($batchId, $companyId) !== null) {
            return;
        }

        $order = $this->orders->findById($orderId, $companyId);
        if ($order === null
            || $order->getStatus() !== ServiceOrderStatus::APPROVED
            || $order->isControlledService()
            // An AI order picks its females one by one: a newcomer is not inseminated by being there (IA2).
            || $order->isInsemination()) {
            return;
        }

        $this->places->serveBatch($orderId, $companyId, $batchId, $date, true);
        $femaleIds = $this->places->femaleIdsInBatch($batchId, $companyId);
        foreach ($femaleIds as $femaleId) {
            $this->synchronizer->onMovement($femaleId, null, $batchId, $date, 'TRANSFER');
        }

        // H1: a planned service of the batch gives way to the one it joined.
        $batchName = $this->paddocks->findBatch($batchId, $companyId)?->name ?? "#{$batchId}";
        $plans = $this->plannedOrders->absorb($batchId, $batchName, $order, $joining, $date, $companyId, $userId);

        // Answered in the move's place review: only a planned order that gave way is still told (H1).
        if ($femaleIds !== [] && (!$reviewed || $plans !== [])) {
            $this->reportJoined($order->getCode(), $orderId, $batchId, $date, $companyId, $userId, $plans, $reviewed);
        }
    }

    /**
     * P6: the batch joined without being planned. P12 after the start: if it brought females that
     * should not be with the bulls, they stay exposed (it already happened) and are reported to be
     * set aside.
     */
    /** @param list<array<string, mixed>> $plans the planned orders of the batch that gave way (H1) */
    private function reportJoined(string $code, int $orderId, int $batchId, string $date, int $companyId, ?int $userId, array $plans = [], bool $reviewed = false): void
    {
        $batch = $this->placeBatches->read([$batchId], [$batchId], $companyId, $orderId)[0];
        $day = date('d/m/Y', (int) strtotime($date));

        $this->incidents->raise(
            $companyId,
            $orderId,
            null,
            ServiceOrderIncidentType::BATCH_JOINED_SERVICE,
            "{$batch->name} se sumó al servicio {$code} el {$day}" . ($plans === [] ? ' sin estar planificado.' : '. ' . PlannedOrderAbsorber::describe($plans, $batch->name)),
            ['batch_id' => $batchId, 'date' => $date],
            $userId
        );

        $unfit = $reviewed ? [] : $this->policy->unfitFemales($batch);
        if ($unfit === []) {
            return;
        }
        $tags = implode(', ', array_map(static fn (array $f): string => "{$f['tag']} ({$f['reason']})", $unfit));
        $this->incidents->raise(
            $companyId,
            $orderId,
            null,
            ServiceOrderIncidentType::UNFIT_JOINED_SERVICE,
            "Con {$batch->name} llegaron al servicio {$code} el {$day} hembras que no deberían estar con los toros: {$tags}.",
            ['batch_id' => $batchId, 'date' => $date, 'caravan_ids' => array_column($unfit, 'id'), 'caravans' => $unfit],
            $userId
        );
    }

    /**
     * The order a batch joins in a paddock: the only one there, else the one whose bulls came with the
     * move, else the one the user chose; null when several are there and none applies.
     *
     * @param list<int> $here orders whose bulls are in the paddock
     * @param list<int> $followed orders whose bulls came with this move
     */
    public static function orderToJoin(array $here, array $followed, ?int $chosen): ?int
    {
        if (count($here) <= 1) {
            return $here[0] ?? null;
        }
        foreach ($followed as $orderId) {
            if (in_array($orderId, $here, true)) {
                return $orderId;
            }
        }

        return $chosen !== null && in_array($chosen, $here, true) ? $chosen : null;
    }

    /** @param list<int> $batchIds @return list<int> */
    private function ordersServing(array $batchIds, int $companyId): array
    {
        $orderIds = [];
        foreach ($batchIds as $batchId) {
            $orderId = $this->places->runningOrderServing($batchId, $companyId);
            if ($orderId !== null) {
                $orderIds[$orderId] = $orderId;
            }
        }

        return array_values($orderIds);
    }
}
