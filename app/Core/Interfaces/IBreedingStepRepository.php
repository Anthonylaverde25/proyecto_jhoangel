<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\BreedingStepEntity;

interface IBreedingStepRepository
{
    public function save(BreedingStepEntity $step): BreedingStepEntity;

    public function findById(int $id, int $companyId): ?BreedingStepEntity;

    /** Records that the step was undone, as the entity already says. */
    public function markVoided(BreedingStepEntity $step): void;

    /**
     * The females of the batches whose pregnancy can already be decided on: the ones of a service
     * still open are asked about when its order closes.
     *
     * @param list<int> $batchIds
     * @param int|null $closingOrderId the order being closed: its own females count
     * @return list<int>
     */
    public function decidablePregnant(array $batchIds, int $companyId, ?int $closingOrderId = null): array;

    /**
     * The own, open Recría batches.
     *
     * @return array<int, string> name by id
     */
    public function growingBatches(int $companyId, ?int $batchId = null): array;

    /**
     * The females that calved and are in the batch with their calf at foot, not pregnant again.
     *
     * @param list<int> $batchIds
     * @return list<int>
     */
    public function calvedIn(array $batchIds, int $companyId): array;

    /**
     * @param list<int> $caravanIds
     * @return array<int, int> batch id by caravan
     */
    public function batchOf(array $caravanIds, int $companyId): array;

    /**
     * What each female went through before she can pass: her step cannot be dated earlier.
     *
     * @param list<int> $caravanIds
     * @return array<int, array{entered?: string, diagnosed?: string, calved?: string}> Y-m-d
     */
    public function factsBeforePassing(array $caravanIds, int $companyId): array;

    /** @return list<int> every animal in the batch today */
    public function animalsIn(int $batchId, int $companyId): array;

    /**
     * The ones that calved (alive or dead calf) from that day on, the day included.
     *
     * @param list<int> $caravanIds
     * @return list<int>
     */
    public function calvedSince(array $caravanIds, string $date, int $companyId): array;

    /**
     * What the transfer of the step did to the services of the two batches: the ones it took away
     * from the bulls go back to them while they serve, and the ones it put with other bulls leave.
     *
     * @param list<int> $caravanIds
     */
    public function undoExposures(array $caravanIds, int $sourceBatchId, int $targetBatchId, string $date): void;

    /**
     * Steps that still hold, newest first: into a batch, or answered at the closing of an order.
     *
     * @return list<array{id: int, kind: string, stepped_on: string, animals: int, source_batch_name: string, target_batch_name: string}>
     */
    public function standing(int $companyId, ?int $targetBatchId, ?int $serviceOrderId): array;

    /** The last movement on record: what comes after it happened after the step, even the same day. */
    public function lastMovementId(int $companyId): ?int;

    /**
     * «No pasan: son para venta», said of the current pregnancy of each female.
     *
     * @param list<int> $caravanIds
     * @return int how many pregnancies were marked
     */
    public function keepForSale(array $caravanIds, int $companyId, ?int $userId): int;

    /**
     * The user changed their mind: they are asked about again.
     *
     * @param list<int> $caravanIds
     */
    public function clearKeptForSale(array $caravanIds, int $companyId): void;

    /**
     * @param list<int> $caravanIds
     * @return list<int> the ones whose current pregnancy is marked for sale
     */
    public function keptForSaleAmong(array $caravanIds, int $companyId): array;

    /**
     * @param list<int> $batchIds
     * @return list<int> the ones that hold only males, as a Torada: never where pregnant females go
     */
    public function maleOnlyAmong(array $batchIds): array;
}
