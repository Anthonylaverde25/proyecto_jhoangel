<?php

declare(strict_types=1);

namespace App\Application\UseCases\MilestoneWeighings;

use App\Core\Exceptions\MilestoneWeighingException;
use App\Core\Interfaces\IMilestoneWeighingRepository;

/** The problems raised about birth and weaning weighings: listed, and settled with a note. */
final class MilestoneWeighingIncidentsUseCase
{
    public function __construct(
        private readonly IMilestoneWeighingRepository $milestones,
        private readonly ExpireMilestoneWeighingsUseCase $expire,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $companyId, ?string $status = null, ?int $weaningOrderId = null, ?int $birthOrderId = null): array
    {
        ($this->expire)($companyId);

        return $this->milestones->incidents($companyId, $status, $weaningOrderId, $birthOrderId);
    }

    /** @throws MilestoneWeighingException */
    public function resolve(int $companyId, int $id, string $resolution, ?int $userId): void
    {
        $resolution = trim($resolution);
        if ($resolution === '') {
            throw new MilestoneWeighingException('Escribí cómo se resolvió la novedad.', 'RESOLUTION_REQUIRED');
        }

        if (!$this->milestones->resolveIncident($id, $companyId, $resolution, $userId)) {
            throw new MilestoneWeighingException('La novedad no existe o ya estaba resuelta.', 'INCIDENT_NOT_OPEN');
        }
    }
}
