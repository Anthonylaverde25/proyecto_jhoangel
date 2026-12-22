<?php

declare(strict_types=1);

namespace App\Application\DTOs\ServiceOrders;

use App\Core\Enums\ServiceClosureBullAction;
use App\Core\Enums\ServiceClosureRemainingFemalesAction;

/**
 * "Cerrar orden" from an AI client, with the decisions the user stated: vientres stated empty or
 * declared without diagnosis, the bulls still in the batch, the non-pregnant females that would stay with them and
 * where the final empties go.
 */
final readonly class CloseServiceOrderByAiDTO
{
    /**
     * @param list<array{female_caravan_id: int, reason: string, notes: ?string}> $notDiagnosed
     * @param list<int> $emptyFemaleIds pending vientres stated empty at the closing
     * @param list<int> $pregnantFemaleIds pending vientres stated pregnant at the closing
     * @param array<int, \App\Core\Enums\ConceptionOrigin> $conceptionOrigins when each female asked about got pregnant
     * @param array<int, \App\Application\DTOs\Batches\PassToBreedingDTO> $breedingSteps how the pregnant ones become Cría, by Recría batch
     */
    public function __construct(
        public int $serviceOrderId,
        public int $companyId,
        public ?int $userId,
        public string $closingDate,
        public ?string $observations = null,
        public array $notDiagnosed = [],
        public ?int $emptiesTargetBatchId = null,
        public ?ServiceClosureBullAction $bullAction = null,
        public ?int $bullDestinationBatchId = null,
        public ?string $scheduledMovementDate = null,
        public ?ServiceClosureRemainingFemalesAction $remainingFemalesAction = null,
        public ?int $remainingFemalesTargetBatchId = null,
        public array $emptyFemaleIds = [],
        public array $pregnantFemaleIds = [],
        public array $conceptionOrigins = [],
        public array $breedingSteps = []
    ) {
    }
}
