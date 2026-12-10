<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceIncidents;

use App\Core\Enums\ServiceOrderIncidentStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderIncidentRepository;

/**
 * Closes an incident raised without an order with what the user says happened, e.g. «Ya se
 * separaron» on an unplanned crossing seen in time (P13/P16). No service is created.
 */
final class ResolveServiceIncidentUseCase
{
    public function __construct(private readonly IServiceOrderIncidentRepository $incidents)
    {
    }

    /** @throws ServiceOrderDomainException */
    public function __invoke(int $incidentId, int $companyId, string $resolution, ?int $userId): void
    {
        $incident = $this->incidents->find($incidentId, $companyId);
        if ($incident === null || $incident['service_order_id'] !== null) {
            throw ServiceOrderDomainException::domainError('La novedad no existe o pertenece a una orden: resolvela desde la orden.');
        }
        if ($incident['status'] !== ServiceOrderIncidentStatus::OPEN->value) {
            throw ServiceOrderDomainException::domainError('La novedad ya está resuelta.');
        }
        if (trim($resolution) === '') {
            throw ServiceOrderDomainException::domainError('Escribí qué pasó.');
        }

        $this->incidents->resolve($incidentId, trim($resolution), $userId);
    }
}
