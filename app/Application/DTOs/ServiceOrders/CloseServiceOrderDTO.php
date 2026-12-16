<?php

declare(strict_types=1);

namespace App\Application\DTOs\ServiceOrders;

use App\Core\Enums\FemalesAfterService;

final readonly class CloseServiceOrderDTO
{
    /**
     * @param array<int, int> $bullDestinations Map of male_caravan_id => destination_batch_id
     * @param FemalesAfterService|null $femalesAfterService in a juntada, what happens with the order's females still there
     * @param int|null $femalesPaddockId with MOVE_OUT, the paddock they go to
     * @param list<\App\Core\ValueObjects\Place\PlaceDecision> $placeDecisions the answers when that paddock has bulls too
     */
    public function __construct(
        public int $serviceOrderId,
        public int $companyId,
        public int $userId,
        public string $withdrawalDate,
        public ?int $defaultDestinationBatchId = null,
        public array $bullDestinations = [],
        public ?string $observations = null,
        public ?int $completedByEmployeeId = null,
        public ?FemalesAfterService $femalesAfterService = null,
        public ?int $femalesPaddockId = null,
        public array $placeDecisions = []
    ) {
    }
}
