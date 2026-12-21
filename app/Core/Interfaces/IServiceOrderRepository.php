<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\NotDiagnosedReason;
use App\Core\ValueObjects\OtherServiceExposure;
use App\Core\Enums\ReproductiveAptitudeStatus;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceExposureExitReason;

interface IServiceOrderRepository
{
    /**
     * Save/persist a service order.
     *
     * @param array<string, mixed>|null $metadata
     */
    public function save(ServiceOrderEntity $entity, int $actionUserId, ?string $reason = null, ?array $metadata = null): ServiceOrderEntity;

    /**
     * Find a service order by its ID and tenant company ID.
     */
    public function findById(int $id, int $companyId): ?ServiceOrderEntity;

    /**
     * Check if any of the given caravans are currently involved in an active service order.
     * Active orders are in status DRAFT or APPROVED; a female counts only while her exposure
     * is open (one that left the serviced batch is free to join another service).
     * Returns an array of conflicting caravan IDs.
     *
     * @param int[] $caravanIds
     * @return int[]
     */
    public function findActiveOrdersByCaravans(array $caravanIds, int $companyId): array;

    /**
     * The bulls serving today in an active order (DRAFT or APPROVED, male still ACTIVE), with
     * that order: the same rule findActiveOrdersByCaravans() enforces, so a sheet can mark them
     * before the user picks them.
     *
     * @return list<array{caravan_id: int, identification: string, order_id: int, order_code: string, since: ?string, paddock_name: ?string, has_location: bool, batch_id: ?int, left_alone: bool}> left_alone: his order's service ended with him still in the paddock
     */
    public function findBullsInActiveOrders(int $companyId): array;

    /**
     * Bulls whose last exit from an order was for health (injured or sanitary) and that nothing has
     * cleared since: no later order and no veterinary evaluation after that day. A screen that offers
     * them for a service asks first; it never hides them.
     *
     * @return list<array{caravan_id: int, identification: string, order_id: int, order_code: string, retired_on: string, reason: ?string, reason_label: string}>
     */
    public function findBullsRetiredForHealth(int $companyId): array;

    /**
     * The batch each bull of the order goes back to: his own (the Torada), which he does not leave
     * while in service (Potreros, Fase 2). moved_on is the day he joined the order. A bull without
     * a batch is left out: the user says where he goes.
     *
     * @param int[] $bullIds
     * @return array<int, array{batch_id: int, batch_name: string, moved_on: string}> keyed by bull id
     */
    public function findBullOrigins(int $serviceOrderId, array $bullIds, int $companyId): array;

    /**
     * Verify if animals exist, belong to the company, and match the specified sex.
     * Returns a map of ID => Sex.
     *
     * @param int[] $caravanIds
     * @return array<int, string>
     */
    public function verifyAnimalsSexAndOwnership(array $caravanIds, int $companyId): array;

    /**
     * The last code starting with the prefix, read with a row lock so concurrent
     * creations cannot reuse a sequence. Must run inside a transaction.
     */
    public function lockLastCodeWithPrefix(int $companyId, string $prefix): ?string;

    /**
     * A planned order: no animal moves and no exposure opens until it starts.
     *
     * @param array<string, mixed> $attributes columns of the order
     * @param int[] $femaleIds
     * @param int[] $maleIds
     * @param array<int, int> $plannedSemen female_caravan_id => semen item id
     * @param int $batchId the batch the order is planned on (its first served batch)
     * @param int[] $otherBatchIds batches planned to be served together with the order's batch
     */
    public function createPlanned(array $attributes, int $batchId, array $femaleIds, array $maleIds, array $plannedSemen, array $otherBatchIds, string $reason): int;

    /**
     * Changes what a planned order says; its bulls are replaced by the given ones.
     *
     * @param array<string, mixed> $attributes columns of the order
     * @param int[] $maleIds
     */
    public function updatePlanned(int $orderId, int $companyId, array $attributes, array $maleIds, int $userId): void;

    /**
     * An order that ended in the field, born ended with its real dates. With is_unplanned among the
     * attributes, its batch and females are marked as left with the bulls (ServiceEntryKind).
     *
     * @param array<string, mixed> $attributes columns of the order
     * @param int[] $femaleIds
     * @param int $batchId the batch that was served
     * @param list<array{male_caravan_id: int, joined_at: string, retired_at: string}> $bulls
     */
    public function createRegistered(array $attributes, int $batchId, array $femaleIds, array $bulls, ServiceExposureExitReason $exitReason, int $userId, string $reason): int;

    /**
     * Code of an order of the batch that ran on these days, if any. Touching on one day is no overlap.
     */
    public function findOverlappingOrderOnBatch(int $batchId, int $companyId, string $from, string $until): ?string;

    /**
     * Females served in another order on these days.
     *
     * @param int[] $femaleIds
     * @return list<array{identification: string, code: string}>
     */
    public function findOverlappingFemales(array $femaleIds, int $companyId, string $from, string $until): array;

    /**
     * Code of an order where the bull served on these days, if any. Leaving a batch and joining
     * another on the same day is no overlap.
     */
    public function findOverlappingBullOrder(int $bullId, int $companyId, string $from, string $until): ?string;

    /**
     * Females among these with a current gestation.
     *
     * @param int[] $femaleIds
     * @return string[] their identifications
     */
    public function findFemalesWithCurrentGestation(array $femaleIds, int $companyId): array;

    /**
     * Batches of the company among these.
     *
     * @param int[] $batchIds
     * @return int[]
     */
    public function findCompanyBatchIds(array $batchIds, int $companyId): array;

    /**
     * Where each bull was on the given day according to its movements, and whether it moved after
     * another day.
     *
     * @param int[] $bullIds
     * @return list<array{caravan_id: int, batch_id: ?int, current_batch_id: ?int, moved_after: bool}>
     */
    public function findBullLocations(array $bullIds, int $companyId, string $onDay, string $movedAfterDay): array;

    /**
     * Females of the order whose tacto is already loaded: a verdict, a "sin diagnóstico" or a
     * gestation started by this order.
     */
    public function countFemalesWithVerdict(int $orderId, int $companyId): int;

    /**
     * Codes of the orders that continue this one.
     *
     * @return string[]
     */
    public function findChildOrderCodes(int $orderId, int $companyId): array;

    /**
     * The trip of each bull through the order, to void it: his entry and exit movements, the batch
     * he came from, whether he died in the service, and the first movement he made afterwards that
     * the order did not write.
     *
     * @return list<array{caravan_id: int, identification: string, movement_ids: int[], origin_batch_id: ?int, died: bool, later_movement_day: ?string}>
     */
    public function findBullStaysToVoid(int $orderId, int $companyId): array;

    /**
     * Erases those movements and puts each bull where his remaining trip leaves him.
     *
     * @param list<array{caravan_id: int, identification: string, movement_ids: int[], origin_batch_id: ?int, died: bool, later_movement_day: ?string}> $stays
     * @return int[] the batches whose head count changed
     */
    public function undoBullStays(array $stays, int $companyId): array;

    /**
     * The order did not happen: it stays in the history as cancelled, with its reason and what was
     * undone, and its days stop holding bulls or females.
     *
     * @param array<string, mixed> $metadata
     */
    public function markVoided(int $orderId, int $companyId, int $userId, string $reason, array $metadata): void;

    /** Day (Y-m-d) of the latest recorded movement of the animal, if it ever moved. */
    public function findLastBullMovementDay(int $bullId, int $companyId): ?string;

    /**
     * Day (Y-m-d) of the first movement of the animal strictly between these two days, if any: on
     * those days it was moved somewhere else. The boundary days themselves are not counted.
     */
    public function findBullMovementDayBetween(int $bullId, int $companyId, string $from, string $until): ?string;

    /**
     * A dated movement of a bull, between batches declared by the operator. It does not change the
     * batch the bull is in today.
     */
    public function recordBullMovement(int $bullId, int $companyId, int $fromBatchId, int $toBatchId, string $date, string $observations): void;

    /**
     * Puts the bull in the batch.
     *
     * @return ?int the batch it was in, or null when it did not change
     */
    public function relocateBull(int $bullId, int $companyId, int $batchId): ?int;

    /**
     * The active (DRAFT or APPROVED) service serving a batch, as a lightweight reference: the
     * order with an open (planned or running) served-batch row for it.
     *
     * @return array{id: int, status: string, is_controlled_service: bool, service_method: string, entry_kind: string}|null
     */
    public function findActiveServiceOnBatch(int $batchId): ?array;

    /**
     * The order still open on a batch: running, or over and waiting for its diagnosis. The oldest
     * one, because it is the first that has to be closed. An order where the batch was only left with
     * the bulls, and already left, does not count: it never chose the batch.
     *
     * @param int|null $exceptOrderId the order asking, when it is itself a draft
     * @return array{id: int, code: string, status: string, entry_kind: string}|null entry_kind UNPLANNED = it is
     *         with those bulls right now without planning it
     */
    public function findUnclosedOrderOnBatch(int $batchId, ?int $exceptOrderId = null): ?array;

    /**
     * The planned orders that name the batch (H1): when the batch joins another service they are
     * cancelled or lose the batch.
     *
     * @return list<int>
     */
    public function findPlannedOrderIdsServingBatch(int $batchId, int $companyId): array;

    /** Takes a batch out of a planned order: its row and the females of that batch. */
    public function dropBatchFromPlanned(int $orderId, int $batchId, int $companyId): void;

    /**
     * The orders in service or waiting for their diagnosis that hold these females; all of them when null.
     *
     * @param int[]|null $femaleIds
     * @return int[]
     */
    public function findOpenOrderIdsHoldingFemales(?array $femaleIds, int $companyId): array;

    /**
     * Every service order run on a batch, newest first.
     *
     * @return ServiceOrderEntity[]
     */
    public function findByBatch(int $batchId, int $companyId): array;

    public function isFemaleInOrder(int $orderId, int $femaleId): bool;

    /**
     * Start (or reopen) the exposure of a female to the service, in the batch she is in. A new row
     * takes the entry kind given; reopening never turns a chosen female into an unplanned one.
     */
    public function openFemaleExposure(int $orderId, int $companyId, int $femaleId, string $date, bool $joinedAfterStart, ?int $exposedBatchId = null, ServiceEntryKind $entryKind = ServiceEntryKind::CHOSEN): void;

    /** End the open exposures of the females that are in a batch now. Returns how many. */
    public function closeExposuresOfBatch(int $orderId, int $batchId, string $date, ServiceExposureExitReason $reason): int;

    /** The batch an exposed female is in now, for an order that serves several. */
    public function updateExposedBatch(int $orderId, int $femaleId, int $batchId): void;

    /**
     * End the open exposure of a female. Returns false when she had none.
     */
    public function closeFemaleExposure(int $orderId, int $femaleId, string $date, ServiceExposureExitReason $reason): bool;

    /**
     * End every open exposure of the order, and with it the batches it serves and the bulls'
     * place. Returns how many exposures were closed.
     */
    public function closeOpenExposures(int $orderId, string $date, ServiceExposureExitReason $reason): int;

    /**
     * List all service orders of a company.
     *
     * @return \App\Core\Entities\ServiceOrderEntity[]
     */
    public function listAll(int $companyId): array;

    /**
     * Keep on the order the sanitary status a bull was admitted with (null = never evaluated).
     */
    public function recordBullSanitaryStatusAtEntry(int $orderId, int $maleId, ?ReproductiveAptitudeStatus $status): void;

    /**
     * The diagnosis round of the order on that day; created with the first verdict of the day.
     */
    public function findOrCreateDiagnosisRound(int $orderId, int $companyId, string $roundDate): int;

    /**
     * Current verdict row of a female in the order, or null when she is not part of it.
     *
     * @return array{reproductive_status: string, diagnosed_at: ?string, exposed_until: ?string, gestation_id: ?int}|null
     */
    public function findFemaleVerdict(int $orderId, int $femaleId): ?array;

    /**
     * Days the females were with the bulls of other orders with no tacto of theirs there and no
     * pregnancy ended since: started orders, closed ones included; never a cancelled one.
     *
     * @param list<int> $femaleIds
     * @return array<int, list<OtherServiceExposure>> by female, the latest first
     */
    public function findOtherExposures(array $femaleIds, int $exceptOrderId, int $companyId): array;

    /**
     * @param list<string> $codes
     * @return array<string, int> order ids by code
     */
    public function findIdsByCode(array $codes, int $companyId): array;

    /** A line in the history of the order that changes nothing in it. */
    public function addHistoryNote(int $orderId, int $companyId, ?int $userId, string $note): void;

    /** Recomputes the pregnancy rate of a closed order after one of its verdicts changed. */
    public function refreshFinalPregnancyRate(int $orderId, int $companyId): void;

    /**
     * Last verdict the history holds for the female (even if she was reopened as pending since).
     */
    public function findLatestDiagnosedVerdict(int $orderId, int $femaleId): ?FemaleReproductiveVerdict;

    /**
     * Keeps a verdict in the history of its round and makes it the current one of the female.
     */
    public function recordFemaleVerdict(
        int $orderId,
        int $companyId,
        int $femaleId,
        int $roundId,
        FemaleReproductiveVerdict $verdict,
        string $diagnosedAt,
        ?int $userId,
        ?int $gestationId = null,
        ?string $gestationStage = null,
        ?float $gestationMonths = null,
        ?NotDiagnosedReason $notDiagnosedReason = null,
        ?string $notDiagnosedNotes = null
    ): void;

    /**
     * Empty verdicts given while the female was still exposed go back to UNCHECKED: she may have
     * conceived afterwards. The verdict stays in the history. Returns the females reopened.
     *
     * @return int[]
     */
    public function reopenProvisionalEmpties(int $orderId): array;

    /**
     * A female that died or was sold before any verdict will never be diagnosed: in every order
     * still waiting for verdicts she is resolved as EXITED.
     */
    public function markExitedWhereUnchecked(int $femaleId): void;

    /**
     * A pregnancy lost before its order was closed: the female needs a new verdict.
     */
    public function reopenLostPregnancy(int $gestationId): void;

    /**
     * The batches that were with the order's bulls: every batch it served or plans to, except
     * those that left the bulls behind (LEFT_PADDOCK).
     *
     * @return list<int>
     */
    public function servedBatchIdsOf(int $orderId): array;

    /**
     * Females of the order, other than the pregnant and the exited ones, still in a batch that was
     * with the bulls (servedBatchIdsOf).
     *
     * @param string[] $verdicts restricts to these verdicts when given
     * @param int|null $inBatchId restricts to the females now in this served batch
     * @return int[]
     */
    public function findNonPregnantFemalesWithBulls(int $orderId, array $verdicts = [], ?int $inBatchId = null): array;

    /**
     * The bulls end their part in the order without leaving the batch (they stay, or leave later
     * through a transfer order).
     */
    public function completeActiveBulls(int $orderId, string $date): void;

    /**
     * Rounds of the order and every female with her current verdict, previous verdict, current
     * batch and gestation data (with its confirmed sire, if any). Read model for the diagnosis screens.
     *
     * @return array{rounds: list<array<string, mixed>>, females: list<array<string, mixed>>}
     */
    public function getDiagnosisDetail(int $orderId, int $companyId): array;

    /**
     * Flat read model of one service order (batch, farm, bulls with breed/status, females and
     * controlled sire assignments) for building an outbound WhatsApp summary.
     *
     * @return array{
     *   id: int,
     *   code: string,
     *   status: string,
     *   employee_id: ?int,
     *   service_method: string,
     *   service_type: string,
     *   is_controlled_service: bool,
     *   batch_name: string,
     *   farm_name: ?string,
     *   planned_start_date: string,
     *   planned_end_date: ?string,
     *   actual_start_date: ?string,
     *   actual_end_date: ?string,
     *   observations: ?string,
     *   bulls: list<array{id: int, identification: string, breed: ?string, status: string}>,
     *   females: list<array{id: int, identification: string, assigned_male_caravan_id: ?int, exposed_from: ?string, exposed_until: ?string}>
     * }|null
     */
    public function findWhatsAppShareContext(int $orderId, int $companyId): ?array;
}
