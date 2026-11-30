<?php

declare(strict_types=1);

namespace App\Application\DTOs;

final readonly class RegisterGestationDiagnosisDTO
{
    public function __construct(
        public int $caravanId,
        public int $serviceOrderId,
        public bool $isPregnant,
        public ?string $gestationStage = null,
        public ?float $gestationMonths = null,
        /** Day of the diagnosis round; today when not given. */
        public ?string $diagnosisDate = null,
        public ?int $emptyDestinationBatchId = null,
        public ?int $userId = null,
        /** Sent with the closing of the order, which decides where the non-pregnant go. */
        public bool $atClosing = false
    ) {
    }

    /** The same verdict, recorded as part of closing the order. */
    public function atClosing(): self
    {
        return new self(
            caravanId: $this->caravanId,
            serviceOrderId: $this->serviceOrderId,
            isPregnant: $this->isPregnant,
            gestationStage: $this->gestationStage,
            gestationMonths: $this->gestationMonths,
            diagnosisDate: $this->diagnosisDate,
            emptyDestinationBatchId: $this->emptyDestinationBatchId,
            userId: $this->userId,
            atClosing: true
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return self
     */
    public static function fromArray(array $data): self
    {
        return new self(
            caravanId: (int) ($data['caravan_id'] ?? 0),
            serviceOrderId: (int) ($data['service_order_id'] ?? 0),
            isPregnant: filter_var($data['is_pregnant'] ?? false, FILTER_VALIDATE_BOOLEAN),
            gestationStage: isset($data['gestation_stage']) && $data['gestation_stage'] !== '' ? (string) $data['gestation_stage'] : null,
            gestationMonths: isset($data['gestation_months']) && $data['gestation_months'] !== '' ? (float) $data['gestation_months'] : null,
            diagnosisDate: isset($data['diagnosis_date']) ? (string) $data['diagnosis_date'] : null,
            emptyDestinationBatchId: isset($data['empty_destination_batch_id']) && $data['empty_destination_batch_id'] !== ''
                ? (int) $data['empty_destination_batch_id']
                : null,
            userId: isset($data['user_id']) ? (int) $data['user_id'] : null
        );
    }
}
