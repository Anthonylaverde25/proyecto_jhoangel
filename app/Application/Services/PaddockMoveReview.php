<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\PaddockStaySource;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\ValueObjects\Place\PlaceDecision;
use App\Core\ValueObjects\Place\PlaceGroup;
use App\Core\ValueObjects\Place\PlaceSnapshot;
use App\Core\ValueObjects\ServicePlaceChoice;

/**
 * The place review of a move (Potreros, follow-up of P12): a move that brings bulls and females of
 * another batch together asks, before it is written, the same questions as «Iniciar servicio».
 *
 * Two ways they meet in the target paddock:
 * - the bulls travel with their batches (the order follows them) and find other batches there;
 * - a batch enters a paddock where an order's bulls already are.
 *
 * Only the batches that meet the bulls in this move are asked about: a batch already in the service
 * was reviewed when it started or joined. Nothing is blocked: «Quedan con los toros, pero no lo
 * planifiqué» is always an answer. The groups and the checks are ServicePlaceReview's, so both reviews say the same.
 */
final class PaddockMoveReview
{
    public function __construct(
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServiceOrderRepository $orders,
        private readonly IPaddockRepository $paddocks,
        private readonly ServicePlaceReview $review,
    ) {
    }

    /**
     * The questions of the move with the answers given so far, or null when no bulls meet other
     * females in it.
     *
     * @param list<int> $movingBatchIds
     * @param list<PlaceDecision> $decisions
     * @return array{order_id: int, code: string, paddock_id: int, bulls: int, read: array{snapshot: PlaceSnapshot, groups: list<PlaceGroup>, plan: ServicePlacePlan, missing: array<string, string>}}|null
     */
    public function read(array $movingBatchIds, ?int $toPaddockId, string $date, int $companyId, ?bool $bullsGo, array $decisions = [], ?int $joinOrderId = null): ?array
    {
        $encounter = $this->encounter($movingBatchIds, $toPaddockId, $companyId, $bullsGo, $joinOrderId);
        if ($encounter === null) {
            return null;
        }

        $read = $this->review->read(
            $encounter['served'],
            ServicePlaceChoice::paddock($encounter['paddock_id']),
            $date,
            $companyId,
            $encounter['bulls'],
            $decisions,
            $encounter['order_id'],
            $encounter['meeting'],
        );

        return $read['groups'] === [] ? null : [
            'order_id' => $encounter['order_id'],
            'code' => $encounter['code'],
            'paddock_id' => $encounter['paddock_id'],
            'bulls' => count($encounter['bulls']),
            'read' => $read,
        ];
    }

    /**
     * Checks the answers before anything moves; null when the move asks nothing.
     *
     * @param list<int> $movingBatchIds
     * @param list<PlaceDecision> $decisions
     * @return array{plan: ServicePlacePlan, order_id: int}|null
     *
     * @throws \App\Core\Exceptions\ServicePlaceException under place_decisions.{group key}
     */
    public function settle(array $movingBatchIds, ?int $toPaddockId, string $date, int $companyId, ?bool $bullsGo, array $decisions, ?int $joinOrderId = null): ?array
    {
        $encounter = $this->encounter($movingBatchIds, $toPaddockId, $companyId, $bullsGo, $joinOrderId);
        if ($encounter === null) {
            return null;
        }

        $plan = $this->review->settle(
            $encounter['served'],
            ServicePlaceChoice::paddock($encounter['paddock_id']),
            $date,
            $companyId,
            $encounter['bulls'],
            $decisions,
            $encounter['order_id'],
            $encounter['meeting'],
        );

        return ['plan' => $plan, 'order_id' => $encounter['order_id']];
    }

    /** Sets the unfit females aside and moves the other batches out, before the move itself. */
    public function carryOut(ServicePlacePlan $plan, string $date, int $companyId, ?int $userId, PaddockStaySource $source): void
    {
        $this->review->carryOut($plan, $date, $companyId, $userId, 'Apartada de los toros al mover el lote.', $source);
    }

    /** The groups left with the bulls on purpose, noted on the order (UNWANTED_EXPOSURE). */
    public function recordAccepted(ServicePlacePlan $plan, int $orderId, int $companyId, ?int $userId): void
    {
        $this->review->recordAccepted($plan, $orderId, $companyId, $userId);
    }

    /**
     * Which order's bulls end up in the target paddock and who meets them for the first time.
     * Mirrors ServiceOrderPaddockFollower: the bulls go with their batches when told so, or by
     * default when every served batch of the order moves; a batch already served stays as it is.
     *
     * @param list<int> $movingBatchIds
     * @return array{order_id: int, code: string, paddock_id: int, bulls: list<int>, served: list<int>, meeting: PlaceEncounter}|null
     */
    private function encounter(array $movingBatchIds, ?int $toPaddockId, int $companyId, ?bool $bullsGo, ?int $joinOrderId = null): ?array
    {
        if ($toPaddockId === null || $movingBatchIds === []) {
            return null;
        }

        $following = null;
        foreach ($this->ordersServing($movingBatchIds, $companyId) as $orderId) {
            if ($this->places->currentLocationOf($orderId, $companyId)?->paddockId === $toPaddockId) {
                continue;
            }
            $staying = array_diff(
                array_map(static fn ($row): int => (int) $row->batchId, $this->places->runningBatchesOf($orderId, $companyId)),
                $movingBatchIds
            );
            if ($bullsGo ?? $staying === []) {
                $following ??= $orderId;
            }
        }

        // With another order's bulls there too (a juntada) the review is the arriving order's: the
        // batches the other order serves stay in it and are not asked about.
        $orderId = $following ?? ServiceOrderPaddockFollower::orderToJoin($this->places->ordersInPaddock($toPaddockId, $companyId), [], $joinOrderId);
        $order = $orderId !== null ? $this->orders->findById($orderId, $companyId) : null;
        if ($order === null || !JoinableServices::takesBatches($order)) {
            return null;
        }

        $occupants = [];
        foreach ($this->paddocks->batchesIn($toPaddockId, $companyId) as $batch) {
            if ($batch->canOccupyAPaddock() && !in_array($batch->id, $movingBatchIds, true)) {
                $occupants[] = $batch->id;
            }
        }

        $served = [];
        $arriving = [];
        $newcomers = [];
        foreach ($movingBatchIds as $batchId) {
            if ($this->places->runningOrderServing($batchId, $companyId) === $orderId) {
                $served[] = $batchId;
            } else {
                $arriving[] = $batchId;
                $newcomers[] = $batchId;
            }
        }
        foreach ($occupants as $batchId) {
            $serving = $this->places->runningOrderServing($batchId, $companyId);
            if ($serving === $orderId) {
                $served[] = $batchId;
            } elseif ($serving === null && $following !== null) {
                // The bulls arrive where this batch already was.
                $newcomers[] = $batchId;
            }
        }

        if ($newcomers === []) {
            return null;
        }

        return [
            'order_id' => $orderId,
            'code' => $order->getCode(),
            'paddock_id' => $toPaddockId,
            'bulls' => array_values(array_map('intval', $order->getActiveMaleCaravanIds())),
            'served' => $served,
            'meeting' => new PlaceEncounter($arriving, $newcomers, $order->getCode()),
        ];
    }

    /**
     * @param list<int> $batchIds
     * @return list<int>
     */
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
