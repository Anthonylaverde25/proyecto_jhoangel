<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\BatchEntity;

interface IBatchRepository
{
    /**
     * @return BatchEntity[]
     */
    public function findAll(?string $batchType = null, ?string $scope = null): array;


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

    public function findSystemBatchByType(string $typeCode): ?BatchEntity;

    /**
     * Active non-system batch names for a given company (used for speech-to-text vocabulary hints).
     *
     * @return list<string>
     */
    public function findActiveNamesByCompanyId(int $companyId): array;
}

