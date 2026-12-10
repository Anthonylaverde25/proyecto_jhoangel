<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Entities\ServiceOrderLocationEntity;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * Where a natural service has been (P18) and the incidents of the order, for its detail: the place
 * timeline with who moved it, and every incident with the actions an open one still takes.
 */
final class GetServiceOrderPlaceUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServiceOrderIncidentRepository $incidents,
    ) {
    }

    /** @return array{locations: list<array<string, mixed>>, incidents: list<array<string, mixed>>} */
    public function __invoke(int $orderId, int $companyId): array
    {
        if ($this->orders->findById($orderId, $companyId) === null) {
            throw ServiceOrderDomainException::notFound();
        }

        return [
            'locations' => array_map(static fn (ServiceOrderLocationEntity $location): array => [
                'id' => $location->id,
                'place' => $location->placeLabel(),
                'paddock' => $location->paddockId === null ? null : ['id' => $location->paddockId, 'name' => $location->paddockName],
                'entered_on' => $location->enteredOn,
                'left_on' => $location->leftOn,
                'source' => $location->source->value,
                'source_label' => $location->source->label(),
                'moved_by' => $location->movedByName,
            ], $this->places->locationsOf($orderId, $companyId)),
            'incidents' => $this->incidents->listByOrder($orderId),
        ];
    }
}
