<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Entities\PaddockEntity;
use App\Core\Enums\PaddockStayExitSource;
use App\Core\Enums\PaddockStaySource;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockCategoryWeight;
use App\Core\ValueObjects\PaddockOccupant;

/**
 * Paddocks and batch stays. Every query filters by company explicitly.
 */
interface IPaddockRepository
{
    public function findById(int $id, int $companyId): ?PaddockEntity;

    /** The paddock row locked until the transaction ends: one outline change at a time. */
    public function findForUpdate(int $id, int $companyId): ?PaddockEntity;

    /** Active ones first, then by name. @return list<PaddockEntity> */
    public function findAll(int $companyId, bool $onlyActive = false): array;

    public function create(PaddockEntity $paddock): PaddockEntity;

    public function save(PaddockEntity $paddock): PaddockEntity;

    public function nameTaken(int $companyId, string $name, ?int $exceptId = null): bool;

    public function codeTaken(int $companyId, string $code, ?int $exceptId = null): bool;

    /** A batch as the paddock rules see it, or null when it is not one of the company's. */
    public function findBatch(int $batchId, int $companyId): ?PaddockBatch;

    /** The batches in a paddock today. @return list<PaddockBatch> */
    public function batchesIn(int $paddockId, int $companyId): array;

    /** Every batch in a paddock today, in one read. @return list<PaddockOccupant> */
    public function occupants(int $companyId): array;

    /**
     * The resident animals of every occupied paddock today, by category: the same definition as a
     * batch's composition (in possession, bulls out on a service left out). A category of both sexes
     * (Ternero) also carries its sexes.
     *
     * @return array<int, list<PaddockCategoryWeight>> by paddock id
     */
    public function categoryWeightsByPaddock(int $companyId): array;

    /**
     * Each category of each batch in a paddock today, bulls out on a service left out: what a
     * paddock weighing is written down against.
     *
     * @return list<PaddockCategoryWeight>
     */
    public function categoryWeightsByBatch(int $paddockId, int $companyId): array;

    /** Own active batches that could be in a paddock and are in none. @return list<PaddockBatch> */
    public function batchesWithoutPaddock(int $companyId): array;

    /** How many caravans the batch holds now. */
    public function caravanCount(int $batchId): int;

    /**
     * The batches the given caravans are in, with how many of them each holds and how many it holds in all.
     *
     * @param list<int> $caravanIds
     * @return list<array{batch_id: int, leaving: int, total: int}>
     */
    public function sourceBatchesOf(array $caravanIds, int $companyId): array;

    /** The batch's current stay, if it is in a paddock. */
    public function openStayOf(int $batchId, int $companyId): ?BatchPaddockStayEntity;

    /** The batch's most recent stay, open or closed. */
    public function lastStayOf(int $batchId, int $companyId): ?BatchPaddockStayEntity;

    /** Current stays of the company, optionally of one paddock. @return list<BatchPaddockStayEntity> */
    public function openStays(int $companyId, ?int $paddockId = null): array;

    /** Every stay of a batch, newest first. @return list<BatchPaddockStayEntity> */
    public function staysOfBatch(int $batchId, int $companyId): array;

    /** Every stay in a paddock, newest first. @return list<BatchPaddockStayEntity> */
    public function staysOfPaddock(int $paddockId, int $companyId): array;

    /** The day each paddock was last left, for those empty today. @return array<int, string> paddock id => date */
    public function lastLeftOnByPaddock(int $companyId): array;

    public function openStay(int $companyId, int $batchId, int $paddockId, string $enteredOn, PaddockStaySource $source, ?int $userId): BatchPaddockStayEntity;

    public function closeStay(int $stayId, int $companyId, string $leftOn, PaddockStayExitSource $exitSource): void;

    /** Undoes a close: the stay is current again. */
    public function reopenStay(int $stayId, int $companyId): void;
}
