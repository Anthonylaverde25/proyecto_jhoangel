<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * Where each active bull of an order came from, so "Sustituir" and "Retirar torada" can offer to
 * send him back. The origin is the one his movements record; without one it stays null and the
 * user picks the destination.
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

        $bullIds = array_map('intval', $order->getActiveMaleCaravanIds());
        $origins = $this->orders->findBullOrigins($order->getBatchId(), $bullIds, $companyId);

        return array_map(static fn (int $bullId): array => [
            'caravan_id' => $bullId,
            'batch_id'   => $origins[$bullId]['batch_id'] ?? null,
            'batch_name' => $origins[$bullId]['batch_name'] ?? null,
            'moved_on'   => $origins[$bullId]['moved_on'] ?? null,
        ], array_values(array_unique($bullIds)));
    }
}
