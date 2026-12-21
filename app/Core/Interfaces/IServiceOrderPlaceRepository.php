<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\ServiceOrderBatchEntity;
use App\Core\Entities\ServiceOrderLocationEntity;
use App\Core\Enums\HeiferDestination;
use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceExposureExitReason;

/**
 * The batches a service order serves and where its bulls are (Potreros, Fase 2). Kept apart from
 * IServiceOrderRepository, which already holds the order's own lifecycle.
 */
interface IServiceOrderPlaceRepository
{
    /** @return list<ServiceOrderBatchEntity> every row of the order, oldest first */
    public function batchesOf(int $serviceOrderId, int $companyId): array;

    /** @return list<ServiceOrderBatchEntity> the batches the order serves now */
    public function runningBatchesOf(int $serviceOrderId, int $companyId): array;

    /** The running order that serves the batch, or null. */
    public function runningOrderServing(int $batchId, int $companyId): ?int;

    public function serveBatch(int $serviceOrderId, int $companyId, int $batchId, ?string $servedFrom, bool $joinedAfterStart = false, ServiceEntryKind $entryKind = ServiceEntryKind::CHOSEN): int;

    /** Each exposed female without one gets the batch she is in now as her exposed batch. */
    public function stampExposedBatches(int $serviceOrderId, int $companyId): void;

    public function stopServing(int $rowId, int $companyId, string $servedUntil, ServiceExposureExitReason $reason): void;

    public function currentLocationOf(int $serviceOrderId, int $companyId): ?ServiceOrderLocationEntity;

    /** @return list<ServiceOrderLocationEntity> oldest first */
    public function locationsOf(int $serviceOrderId, int $companyId): array;

    /** The order whose bulls are in the paddock now (the first that arrived, when several are), or null. */
    public function orderInPaddock(int $paddockId, int $companyId): ?int;

    /** @return list<int> every order whose bulls are in the paddock now, the first that arrived first */
    public function ordersInPaddock(int $paddockId, int $companyId): array;

    /**
     * The bulls serving today where their order is (an open location with a paddock), with their own
     * batch: a paddock counts who is in it, while each bull keeps belonging to his batch (his Torada).
     * A place not registered gives no row: the bull stays counted with his batch.
     *
     * @return list<array{caravan_id: int, tag: string, order_id: int, code: string, batch_id: ?int, paddock_id: int, since: string}>
     */
    public function servingBulls(int $companyId): array;

    /**
     * The order served batches, none is served now and its location is still open: its last
     * females left and the bulls stayed (service ended, bulls not withdrawn). Null otherwise.
     *
     * @return array{paddock_id: ?int, paddock_name: ?string, ended_on: string}|null
     */
    public function bullsLeftAloneIn(int $serviceOrderId, int $companyId): ?array;

    /**
     * The days the order's bulls shared a paddock with another order's bulls (a juntada), one row per
     * stretch; until null = they are still together.
     *
     * @return list<array{service_order_id: int, code: string, paddock_id: int, paddock_name: ?string, from: string, until: ?string}>
     */
    public function joiningsOf(int $serviceOrderId, int $companyId): array;

    /**
     * The other orders' bulls that were with this order's females during a juntada, each stay clipped
     * to the days they were together. A stay with batch_id is for the females of that batch only: they
     * stayed with those bulls after the order ended its service (FEMALES_LEFT_WITH_BULLS).
     *
     * @return list<array{male_caravan_id: int, identification: string, joined_at: string, retired_at: ?string, service_order_id: int, code: string, batch_id?: int}>
     */
    public function joinedBullStaysOf(int $serviceOrderId, int $companyId): array;

    public function openLocation(int $serviceOrderId, int $companyId, ?int $paddockId, string $enteredOn, PaddockStaySource $source, ?int $userId): int;

    public function closeLocation(int $locationId, int $companyId, string $leftOn): void;

    /**
     * A bull that stayed with the other rodeo when two services split up: he leaves one order on the
     * date and serves the other from that day.
     */
    public function passBull(int $bullId, int $fromOrderId, int $toOrderId, string $date, int $companyId, string $note): void;

    /**
     * Heifers (Vaquillona) in each batch today, for the warning when they end up with another order's bulls.
     *
     * @param list<int> $batchIds
     * @return array<int, int> batch id => heifers, only batches that have any
     */
    public function heifersIn(array $batchIds, int $companyId): array;

    /** @return list<int> the females in a batch today (dead or sold ones are in no live batch) */
    public function femaleIdsInBatch(int $batchId, int $companyId): array;

    /**
     * @param list<int> $batchIds
     * @return list<int> those of the batches whose current stay is in the paddock
     */
    public function batchesStillIn(array $batchIds, int $paddockId, int $companyId): array;

    /** What the user said the heifers of that batch are for, on its latest row in the order. */
    public function setHeiferDestination(int $serviceOrderId, int $batchId, int $companyId, HeiferDestination $destination): void;

    /** @return array<int, HeiferDestination> by batch; a batch nobody was asked about is not there */
    public function heiferDestinationsOf(int $serviceOrderId, int $companyId): array;
}
