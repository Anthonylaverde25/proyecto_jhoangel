<?php

declare(strict_types=1);

namespace App\Application\DTOs\ServiceOrders;

use App\Core\Enums\ServiceMethod;

/** The "Nueva orden" sheet: what is common to its batches, and the batches. */
final readonly class IssueServiceOrdersDTO
{
    /** @param list<ServiceOrderLotDTO> $lots */
    public function __construct(
        public int $companyId,
        public int $userId,
        public ServiceMethod $serviceMethod,
        public string $startDate,
        public ?string $endDate,
        public ?string $observations,
        public array $lots,
        /** The user includes the females that would not rest enough after calving before the service ends. */
        public bool $acceptNotRested = false,
        public ?int $employeeId = null
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, int $companyId, int $userId): self
    {
        return new self(
            companyId: $companyId,
            userId: $userId,
            serviceMethod: ServiceMethod::from((string) $data['service_method']),
            startDate: substr((string) $data['start_date'], 0, 10),
            endDate: isset($data['end_date']) ? substr((string) $data['end_date'], 0, 10) : null,
            observations: $data['observations'] ?? null,
            lots: array_values(array_map(ServiceOrderLotDTO::fromArray(...), (array) $data['lots'])),
            acceptNotRested: (bool) ($data['accept_not_rested'] ?? false),
            employeeId: isset($data['employee_id']) ? (int) $data['employee_id'] : null
        );
    }
}
