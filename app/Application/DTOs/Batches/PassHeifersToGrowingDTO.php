<?php

declare(strict_types=1);

namespace App\Application\DTOs\Batches;

use App\Core\Enums\HeiferDestination;

/** «Pasar a Recría»: the heifers of a fattening batch that will go to a service. */
final readonly class PassHeifersToGrowingDTO
{
    /** @param list<int> $caravanIds */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public int $sourceBatchId,
        public array $caravanIds,
        public string $date,
        public HeiferDestination $destination,
        /** An existing Recría batch, or null to open the one named below. */
        public ?int $targetBatchId = null,
        public ?string $newBatchName = null,
        public ?bool $newBatchIsConfined = null,
    ) {
    }
}
