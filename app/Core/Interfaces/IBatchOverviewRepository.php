<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

/**
 * Raw facts about the animals currently in a batch, read for the batch page. Every method
 * counts the caravans the batch holds today: a document that took an animal elsewhere no
 * longer speaks for this batch. The composition and the weights describe its herd: the bulls of a
 * running service are read apart, with bullsOnService().
 */
interface IBatchOverviewRepository
{
    /**
     * The bulls a running service keeps in the batch for now.
     *
     * @return list<array{caravan_id: int, identification: ?string, category_name: ?string, weight: ?float, order_id: int, order_code: string, joined_at: ?string, origin_batch_id: ?int, origin_batch_name: ?string}>
     */
    public function bullsOnService(int $batchId): array;

    /**
     * @return array{M: int, H: int}
     */
    public function sexComposition(int $batchId): array;

    /**
     * The total weight adds the animals with a weight on record: the others add nothing to it.
     *
     * @return list<array{category_id: ?int, name: ?string, count: int, weighed_count: int, average_weight: ?float, total_weight: ?float, sexes: ?list<array{sex: string, count: int, weighed_count: int, average_weight: ?float, total_weight: ?float}>}> largest first
     */
    public function categoryComposition(int $batchId): array;

    /**
     * Every weight on record of the animals in the batch today, oldest first. The sex comes only in a
     * category of both sexes (Ternero), the one that is told per sex.
     *
     * @return list<array{caravan_id: int, category_id: ?int, category_name: ?string, sex: ?string, weight: float, date: string}>
     */
    public function categoryWeightReadings(int $batchId): array;

    /**
     * Females in the batch; the pregnant ones, the empty by their last tacto, and the rest of the
     * ones that breed, without a diagnosis that still holds.
     *
     * @return array{females: int, pregnant: int, empty: int, undiagnosed: int}
     */
    public function pregnancyCounts(int $batchId): array;

    /**
     * Females in the batch past their due date without calving (OVERDUE on a birth order that
     * was not cancelled). Closing the order does not close the alert.
     *
     * @return list<array{birth_order_id: int, code: string, count: int}>
     */
    public function overdueBirths(int $batchId, int $companyId): array;

    /**
     * Open incidents of the entry orders that send animals to the batch.
     *
     * @return list<array{entry_order_id: int, code: string, count: int}>
     */
    public function openEntryIncidents(int $batchId, int $companyId): array;

    /**
     * Issued or partial orders with animals still pending that sit in the batch today.
     *
     * @return list<array{kind: string, id: int, code: string, pending_count: int}>
     */
    public function pendingOrders(int $batchId, int $companyId): array;

    /**
     * The service running on the batch (DRAFT or APPROVED), if any: since when the batch is in it and
     * whether it was chosen for it.
     *
     * @return array{id: int, code: string, status: string, since: ?string, is_unplanned: bool}|null
     */
    public function activeServiceOrder(int $batchId): ?array;

    /** The batch was ever with the bulls (or under AI) in an order that was not undone, chosen or not. */
    public function wasEverInService(int $batchId): bool;

    /**
     * Total number of castration candidates in the batch (living male calves without active castration and toritos).
     */
    public function castrationCandidateCount(int $batchId, int $companyId): int;

    /**
     * Total number of dehorning candidates in the batch (living males across all male categories without active dehorning).
     */
    public function dehorningCandidateCount(int $batchId, int $companyId): int;
}
