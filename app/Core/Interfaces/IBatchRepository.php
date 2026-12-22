<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\BatchEntity;

interface IBatchRepository
{
    /**
     * @return BatchEntity[]
     */
    /** @param string|null $paddock a paddock id, or "none" for the batches in no paddock */
    public function findAll(?string $batchType = null, ?string $scope = null, ?string $paddock = null): array;


    public function findById(int $id): ?BatchEntity;

    public function findByNameAndFarmId(string $name, int $farmId): ?BatchEntity;

    /**
     * Active batch of the current company with exactly this name, if any.
     */
    public function findActiveByName(string $name): ?BatchEntity;

    /**
     * Every active batch of the current company with exactly this name: nothing keeps two batches
     * of different types from sharing one.
     *
     * @return BatchEntity[]
     */
    public function findAllActiveByName(string $name): array;

    /**
     * @return BatchEntity[]
     */
    public function findByFarmId(int $farmId, ?string $batchType = null): array;

    public function save(BatchEntity $batch): BatchEntity;

    public function delete(int $id): bool;

    /** Only the system changes it, when what the batch holds is something else; nobody does it by hand. */
    public function changeType(int $batchId, int $batchTypeId): void;

    /** Only a recorded step to Cría, or undoing it, changes the activity of a batch (BreedingStepEntity). */
    public function changeActivity(int $batchId, int $activityId, ?int $batchTypeId): void;

    /**
     * Records a point in the weight series of a batch.
     *
     * `$weight` is nullable on purpose: the average of an empty batch is undefined, and
     * writing a zero there would state that the animals weigh nothing.
     */
    public function addWeight(
        int $batchId,
        ?float $weight,
        string $type,
        \DateTimeInterface $date,
        ?int $activityId = null,
        ?float $totalWeight = null,
        ?int $caravansCount = null,
        ?int $weighedCount = null,
        ?\DateTimeInterface $weightsAsOf = null,
        ?\App\Core\Enums\WeighingTypeCode $weighingType = null,
        ?int $weighingOrderId = null
    ): void;

    /** Most recent point of the weight series of a batch, by date and then by insertion. */
    public function findLatestWeight(int $batchId): ?\App\Core\Entities\BatchWeightEntity;

    public function getWeights(int $batchId): array;

    /** Last point of the weight series on or before a date, by date and then by insertion. */
    public function findWeightAsOf(int $batchId, \DateTimeInterface $date): ?\App\Core\Entities\BatchWeightEntity;

    /**
     * Records a point dated in the past without touching the batch's live aggregate: a past
     * point describes that day, while the batch describes today.
     */
    public function insertPastWeight(
        int $batchId,
        ?float $weight,
        string $type,
        \DateTimeInterface $date,
        ?int $activityId,
        float $totalWeight,
        int $caravansCount,
        int $weighedCount,
        ?\DateTimeInterface $weightsAsOf
    ): void;

    /**
     * Adds animals to every point dated after a day: they were in the batch on those days too.
     * Mass and head counts are additive; the average is derived again from them.
     */
    public function shiftWeightsAfter(int $batchId, \DateTimeInterface $date, int $heads, int $weighed, float $totalWeight): void;

    public function findSystemBatchByType(string $typeCode): ?BatchEntity;

    /**
     * Active non-system batch names for a given company (used for speech-to-text vocabulary hints).
     *
     * @return list<string>
     */
    public function findActiveNamesByCompanyId(int $companyId): array;
}

