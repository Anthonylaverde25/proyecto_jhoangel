<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * The batch each active bull of an order goes back to, so "Sustituir" and "Retirar torada" can
 * offer it: his own batch (the Torada), which he does not leave while in service (Potreros, Fase 2).
 */
final class GetServiceOrderBullOriginsUseCase
{
    public function __construct(private readonly IServiceOrderRepository $orders)
    {
    }

    /**
     * @return list<array{caravan_id: int, batch_id: int|null, batch_name: string|null, moved_on: string|null}>
     *
     * @throws ServiceOrderDomainException when the order does not belong to the company
     */
    public function __invoke(int $serviceOrderId, int $companyId): array
    {
        $order = $this->orders->findById($serviceOrderId, $companyId);
        if ($order === null) {
            throw ServiceOrderDomainException::domainError("La orden de servicio con ID {$serviceOrderId} no existe.");
        }

        $bullIds = array_values(array_unique(array_map('intval', $order->getActiveMaleCaravanIds())));
        $origins = $this->orders->findBullOrigins($serviceOrderId, $bullIds, $companyId);

        return array_map(static fn (int $bullId): array => [
            'caravan_id' => $bullId,
            'batch_id'   => $origins[$bullId]['batch_id'] ?? null,
            'batch_name' => $origins[$bullId]['batch_name'] ?? null,
            'moved_on'   => $origins[$bullId]['moved_on'] ?? null,
        ], $bullIds);
    }
}
