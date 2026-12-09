<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Entities\ServiceOrderBatchEntity;
use App\Core\Entities\ServiceOrderLocationEntity;
use App\Core\Enums\PaddockStaySource;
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

    public function serveBatch(int $serviceOrderId, int $companyId, int $batchId, ?string $servedFrom, bool $joinedAfterStart = false): int;

    /** Each exposed female without one gets the batch she is in now as her exposed batch. */
    public function stampExposedBatches(int $serviceOrderId, int $companyId): void;

    public function stopServing(int $rowId, int $companyId, string $servedUntil, ServiceExposureExitReason $reason): void;

    public function currentLocationOf(int $serviceOrderId, int $companyId): ?ServiceOrderLocationEntity;

    /** @return list<ServiceOrderLocationEntity> oldest first */
    public function locationsOf(int $serviceOrderId, int $companyId): array;

    /** The order whose bulls are in the paddock now, or null. */
    public function orderInPaddock(int $paddockId, int $companyId): ?int;

    public function openLocation(int $serviceOrderId, int $companyId, ?int $paddockId, string $enteredOn, PaddockStaySource $source, ?int $userId): int;

    public function closeLocation(int $locationId, int $companyId, string $leftOn): void;

    /** @return list<int> the females in a batch today (dead or sold ones are in no live batch) */
    public function femaleIdsInBatch(int $batchId, int $companyId): array;
}
