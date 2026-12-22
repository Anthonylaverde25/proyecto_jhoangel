<?php

declare(strict_types=1);

namespace App\Application\DTOs\ServiceOrders;

use App\Core\Enums\ServiceClosureBullAction;
use App\Core\Enums\ServiceClosureRemainingFemalesAction;

/**
 * "Cerrá la orden" as dictated to an AI client: the pending vientres by tag as said (stated empty
 * or without diagnosis), what happens with the bulls still in, the non-pregnant that would stay
 * with them and where the empties go. `dryRun` answers what the closing would do, writing nothing.
 */
final readonly class AiClosingDictationDTO
{
    /**
     * @param list<string> $emptyTags pending vientres stated empty
     * @param list<string> $pregnantTags pending vientres stated pregnant
     * @param list<array{tag: string, reason: string, notes: ?string}> $notDiagnosed
     * @param array<int, \App\Core\Enums\ConceptionOrigin> $conceptionOrigins when each female asked about got pregnant
     */
    public function __construct(
        public int $serviceOrderId,
        public int $companyId,
        public ?int $userId,
        public string $closingDate,
        public bool $dryRun,
        public ?string $observations = null,
        public array $emptyTags = [],
        public array $notDiagnosed = [],
        public ?int $emptiesTargetBatchId = null,
        public ?ServiceClosureBullAction $bullAction = null,
        public ?int $bullDestinationBatchId = null,
        public ?string $scheduledMovementDate = null,
        public ?ServiceClosureRemainingFemalesAction $remainingFemalesAction = null,
        public ?int $remainingFemalesTargetBatchId = null,
        public array $pregnantTags = [],
        /** "El resto no se encontró": every pending vientre not named, without diagnosis for this reason. */
        public ?string $restNotDiagnosedReason = null,
        public array $conceptionOrigins = [],
        /** @var list<array<string, mixed>> how the pregnant ones become Cría, as said (BreedingStepDictation) */
        public array $breedingSteps = []
    ) {
    }
}
