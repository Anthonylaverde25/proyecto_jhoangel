<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceExposureExitReason;

/**
 * A batch a service order serves, between two dates (P17). servedFrom null = planned, not started;
 * servedUntil null = still served. A batch that leaves and comes back gets a new row. entryKind says
 * whether the user chose it or it was left with the bulls without planning it.
 */
final readonly class ServiceOrderBatchEntity
{
    public function __construct(
        public int $id,
        public int $companyId,
        public int $serviceOrderId,
        public int $batchId,
        public ?string $servedFrom,
        public ?string $servedUntil,
        public bool $joinedAfterStart,
        public ?ServiceExposureExitReason $exitReason,
        public ?string $batchName = null,
        public ServiceEntryKind $entryKind = ServiceEntryKind::CHOSEN,
    ) {
    }

    public function isRunning(): bool
    {
        return $this->servedFrom !== null && $this->servedUntil === null;
    }

    public function isPlanned(): bool
    {
        return $this->servedFrom === null;
    }
}
