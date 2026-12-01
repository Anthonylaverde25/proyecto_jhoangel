<?php

declare(strict_types=1);

namespace App\Application\DTOs\ServiceOrders;

/**
 * Tacto verdicts dictated to an AI client, all on the same round day. The order is optional: each
 * tag tells it. `dryRun` checks everything the recording would do and writes nothing.
 * `restPregnant` adds every vientre of the order still sin tactar as pregnant ("el resto preñadas").
 */
final readonly class RecordAiDiagnosesDTO
{
    /**
     * @param list<array{tag: string, is_pregnant: bool, gestation_stage: ?string, gestation_months: ?float, empty_destination_batch_id: ?int}> $diagnoses
     */
    public function __construct(
        public ?int $serviceOrderId,
        public int $companyId,
        public ?int $userId,
        public string $diagnosisDate,
        public bool $dryRun,
        public array $diagnoses,
        public bool $restPregnant = false
    ) {
    }
}
