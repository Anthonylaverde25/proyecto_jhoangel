<?php

declare(strict_types=1);

namespace App\Application\DTOs\ServiceOrders;

/**
 * Tacto verdicts dictated to an AI client for one service order, all on the same round day.
 */
final readonly class RecordAiDiagnosesDTO
{
    /**
     * @param list<array{caravan_id: int, is_pregnant: bool, gestation_stage: ?string, gestation_months: ?float}> $diagnoses
     */
    public function __construct(
        public int $serviceOrderId,
        public int $companyId,
        public ?int $userId,
        public string $diagnosisDate,
        public array $diagnoses
    ) {
    }
}
