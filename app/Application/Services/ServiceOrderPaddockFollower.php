<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceExposureExitReason;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Exceptions\ServicePlaceException;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Services\PaddockOccupancyPolicy;
use App\Core\ValueObjects\Place\PlaceBatch;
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
        private readonly HeiferDestinationReview $heiferReview,
        private readonly HeiferDestinationApplier $heiferDestination,
    ) {
    }

    /**
     * Call after the batches' stays were written, inside the same transaction.
     *
     * @param list<int> $movedBatchIds
     * @param bool|null $bullsGo null: the bulls go when every served batch of their order moved
     * @param ServiceEntryAnswers $answers what the user said of each batch that meets the bulls
     *
     * @param int|null $joinOrderId with several orders' bulls in the paddock, the one a batch without bulls joins
     * @param list<int>|null $bullIdsGoing two services splitting up: the bulls that go with the batches (null: each keeps its own)
     */
    public function afterMove(array $movedBatchIds, ?int $toPaddockId, string $date, int $companyId, ?int $userId, PaddockStaySource $source, ?bool $bullsGo = null, ServiceEntryAnswers $answers = new ServiceEntryAnswers(), ?int $joinOrderId = null, ?array $bullIdsGoing = null, ?bool $sameDayTogether = null): void
    {
        $this->follow($movedBatchIds, $toPaddockId, $date, $companyId, $userId, $source, $bullsGo, $answers, $joinOrderId, $bullIdsGoing, $sameDayTogether);
        // Females left with another order's bulls part from them when either side moves.
        $this->joining->releaseStranded($date, $companyId, $userId);
    }

    /**
     * @param list<int> $movedBatchIds
     * @param list<int>|null $bullIdsGoing
     */
    private function follow(array $movedBatchIds, ?int $toPaddockId, string $date, int $companyId, ?int $userId, PaddockStaySource $source, ?bool $bullsGo, ServiceEntryAnswers $answers, ?int $joinOrderId, ?array $bullIdsGoing, ?bool $sameDayTogether = null): void
    {
        $followed = [];
        foreach ($this->ordersServing($movedBatchIds, $companyId) as $orderId) {
            if ($this->leave($orderId, $movedBatchIds, $toPaddockId, $date, $companyId, $userId, $source, $bullsGo, $bullIdsGoing, $sameDayTogether)) {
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
        // Bulls an ended service left here: nobody joins it; with females it is a crossing until a new order takes them.
        if ($this->orders->findById($orderHere, $companyId)?->getBullsLeftAlone() !== null) {
            $this->crossings->checkLoneBulls($orderHere, $toPaddockId, $date, $companyId, $userId);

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
            $this->join($orderHere, $batchId, $candidates, $date, $companyId, $userId, $answers);
        }
    }

    /** @return bool whether the bulls went with the batches */
    /** @param list<int>|null $bullIdsGoing */
    private function leave(int $orderId, array $movedBatchIds, ?int $toPaddockId, string $date, int $companyId, ?int $userId, PaddockStaySource $source, ?bool $bullsGo, ?array $bullIdsGoing = null, ?bool $sameDayTogether = null): bool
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
            $this->joining->separate($orderId, $date, $companyId, $userId, $bullIdsGoing, $sameDayTogether);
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
        // Its last females left and the bulls stayed: the service ends that day and the order goes on to
        // the tacto. The bulls stay where they are, in their Torada, until a withdrawal or a new order.
        if ($moving !== [] && $staying === []) {
            $paddock = $location?->paddockId !== null ? ($this->paddocks->findById($location->paddockId, $companyId)?->name ?? 'el potrero') : 'el lugar sin registrar';
            $day = date('d/m/Y', (int) strtotime($date));
            $this->orders->addHistoryNote($orderId, $companyId, $userId, "Servicio terminado el {$day}: sus hembras salieron de {$paddock} y los toros quedaron ahí solos. Sigue al tacto con lo que estuvo expuesto.");
        }

        return false;
    }

    private function stopServing(int $orderId, int $rowId, int $batchId, string $date, int $companyId): void
    {
        $this->places->stopServing($rowId, $companyId, $date, ServiceExposureExitReason::LEFT_PADDOCK);
        $this->orders->closeExposuresOfBatch($orderId, $batchId, $date, ServiceExposureExitReason::LEFT_PADDOCK);
    }

    /**
     * A batch that meets the bulls: the order keeps it as chosen or as left with them without
     * planning it, whichever the user said. Nobody else decides it, so without an answer the whole
     * move is refused.
     *
     * @param list<int> $joining every batch that may join the order in this operation
     *
     * @throws ServicePlaceException under place_decisions.batch:{id} or heifers:{id}
     */
    private function join(int $orderId, int $batchId, array $joining, string $date, int $companyId, ?int $userId, ServiceEntryAnswers $answers): void
    {
        // Already served (by this order or another one): nothing joins twice (P13 is 2.6).
        if ($this->places->runningOrderServing($batchId, $companyId) !== null) {
            return;
        }

        $order = $this->orders->findById($orderId, $companyId);
        if ($order === null || !JoinableServices::takesBatches($order)) {
            return;
        }

        $batch = $this->placeBatches->read([$batchId], [$batchId], $companyId, $orderId)[0];
        $exposable = $this->policy->exposableFemales($batch);
        if ($exposable === [] && !$batch->waitsForFemales()) {
            return; // steers, or every female pregnant: the bulls have nobody to serve there
        }

        $kind = $answers->kindOf($batchId) ?? throw ServicePlaceException::on(
            "place_decisions.batch:{$batchId}",
            "Ahí están los toros de {$order->getCode()}: elegí si {$batch->name} entra al servicio o queda con ellos sin planificar."
        );

        $heifers = array_intersect_key($answers->heifers, [$batchId => true]);
        if ($kind === ServiceEntryKind::CHOSEN && $heifers === []) {
            $this->heiferReview->assertNothingToAsk($batch);
        }

        $this->places->serveBatch($orderId, $companyId, $batchId, $date, true, $kind);
        $unfit = array_column($this->policy->unfitFemales($batch), 'id');
        foreach (array_column($exposable, 'id') as $femaleId) {
            $this->synchronizer->onMovement($femaleId, null, $batchId, $date, 'TRANSFER', in_array($femaleId, $unfit, true) ? ServiceEntryKind::UNPLANNED : $kind);
        }

        // Only a batch that enters the service gives its own planned one up (H1).
        if ($kind === ServiceEntryKind::CHOSEN) {
            $entering = array_values(array_filter($joining, static fn (int $id): bool => $answers->kindOf($id) === ServiceEntryKind::CHOSEN));
            $this->plannedOrders->absorb($batchId, $batch->name, $order, $entering, $date, $companyId, $userId, $answers->planBullIds);
            $this->heiferDestination->apply($orderId, $heifers, $date, $companyId, $userId);
            $this->reportUnfit($batch, $order->getCode(), $orderId, $date, $companyId, $userId, $answers);
        }
    }

    /**
     * P12 after the start: unfit females nobody was asked about came with a batch that entered the
     * service. They are exposed (it already happened) and reported to be set aside.
     */
    private function reportUnfit(PlaceBatch $batch, string $code, int $orderId, string $date, int $companyId, ?int $userId, ServiceEntryAnswers $answers): void
    {
        $unfit = array_values(array_filter($this->policy->unfitFemales($batch), static fn (array $f): bool => !$answers->accepts($f['id'])));
        if ($unfit === []) {
            return;
        }
        $day = date('d/m/Y', (int) strtotime($date));
        $tags = implode(', ', array_map(static fn (array $f): string => "{$f['tag']} ({$f['reason']})", $unfit));
        $this->incidents->raise(
            $companyId,
            $orderId,
            null,
            ServiceOrderIncidentType::UNFIT_JOINED_SERVICE,
            "Con {$batch->name} llegaron al servicio {$code} el {$day} hembras que no deberían estar con los toros: {$tags}.",
            ['batch_id' => $batch->id, 'date' => $date, 'caravan_ids' => array_column($unfit, 'id'), 'caravans' => $unfit],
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
