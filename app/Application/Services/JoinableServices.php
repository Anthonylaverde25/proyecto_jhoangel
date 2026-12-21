<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * The services whose bulls are loose in a paddock: any female that enters it is exposed to them. A
 * controlled service or an AI one picks each female, so nobody joins it by being there.
 */
final class JoinableServices
{
    public function __construct(
        private readonly IServiceOrderPlaceRepository $places,
        private readonly IServiceOrderRepository $orders,
    ) {
    }

    /** @return array<int, ServiceOrderEntity> by order id, the first that arrived first */
    public function in(int $paddockId, int $companyId): array
    {
        $open = [];
        foreach ($this->places->ordersInPaddock($paddockId, $companyId) as $orderId) {
            $order = $this->orders->findById($orderId, $companyId);
            if ($order !== null && self::takesBatches($order)) {
                $open[$orderId] = $order;
            }
        }

        return $open;
    }

    /** A service that ended with its bulls left alone takes nobody: a new order takes them (LoneBullsTakeover). */
    public static function takesBatches(ServiceOrderEntity $order): bool
    {
        return $order->getStatus() === ServiceOrderStatus::APPROVED && !$order->isControlledService() && !$order->isInsemination()
            && $order->getBullsLeftAlone() === null;
    }
}
