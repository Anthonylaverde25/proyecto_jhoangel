<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceIncidents;

use App\Core\Interfaces\IServiceOrderIncidentRepository;

/** The service incidents raised without an order (unplanned crossings), by paddock if asked. */
final class ListServiceIncidentsUseCase
{
    public function __construct(private readonly IServiceOrderIncidentRepository $incidents)
    {
    }

    /** @return list<array<string, mixed>> */
    public function __invoke(int $companyId, ?int $paddockId, bool $openOnly): array
    {
        return $this->incidents->listWithoutOrder($companyId, $paddockId, $openOnly);
    }
}
