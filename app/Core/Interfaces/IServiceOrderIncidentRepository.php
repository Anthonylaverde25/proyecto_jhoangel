<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Enums\ServiceOrderIncidentType;

interface IServiceOrderIncidentRepository
{
    /**
     * @param int|null $serviceOrderId null only for an incident seen before any order exists (P13/P16)
     * @param array<string, mixed> $metadata
     */
    public function raise(
        int $companyId,
        ?int $serviceOrderId,
        ?int $femaleCaravanId,
        ServiceOrderIncidentType $type,
        string $detail,
        array $metadata,
        ?int $raisedByUserId,
        ?int $paddockId = null
    ): int;

    /**
     * @return array{id: int, service_order_id: ?int, paddock_id: ?int, female_caravan_id: ?int, type: string, status: string, metadata: array<string, mixed>}|null
     */
    public function find(int $incidentId, int $companyId): ?array;

    /** The open incident of a type in a paddock, if any: a crossing is raised once while it lasts. */
    public function openInPaddock(int $companyId, int $paddockId, ServiceOrderIncidentType $type): ?int;

    /** Ties an incident raised without an order to the order created from it. */
    public function attachToOrder(int $incidentId, int $serviceOrderId): void;

    /** The open incident of that type on the order, if any. */
    public function openForOrder(int $serviceOrderId, ServiceOrderIncidentType $type): ?int;

    /**
     * Open incidents raised without an order (crossings), newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listWithoutOrder(int $companyId, ?int $paddockId, bool $openOnly): array;

    public function resolve(int $incidentId, string $resolution, ?int $userId): void;

    /**
     * @return list<array<string, mixed>>
     */
    public function listByOrder(int $serviceOrderId): array;
}
