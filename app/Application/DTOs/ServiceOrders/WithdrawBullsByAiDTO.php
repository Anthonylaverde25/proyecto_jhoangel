<?php

declare(strict_types=1);

namespace App\Application\DTOs\ServiceOrders;

use App\Core\Enums\FemalesAfterService;

/**
 * "Sacamos los toros" from an AI client. The order comes from its id or from a bull's tag; each
 * bull goes to the batch the user named for him, else to the one named for all, else back to his
 * origin batch. `dryRun` answers what the withdrawal would do and writes nothing.
 */
final readonly class WithdrawBullsByAiDTO
{
    /**
     * @param list<array{bull: string, batch_id: int}> $bullDestinations batches named for single bulls
     */
    public function __construct(
        public int $companyId,
        public ?int $userId,
        public ?int $serviceOrderId,
        public ?string $bullTag,
        public string $withdrawalDate,
        public bool $dryRun,
        public ?int $defaultDestinationBatchId = null,
        public array $bullDestinations = [],
        public ?string $observations = null,
        public ?FemalesAfterService $femalesAfterService = null,
        public ?int $femalesPaddockId = null,
        public array $placeDecisions = []
    ) {
    }
}
