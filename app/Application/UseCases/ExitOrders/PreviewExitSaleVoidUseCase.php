<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Core\Exceptions\ExitOrderDomainException;

/**
 * What voiding a sale would do, shown before the person confirms it: nothing changes here.
 */
final class PreviewExitSaleVoidUseCase
{
    public function __construct(
        private readonly ExitOrderOfCompany $orderOfCompany,
        private readonly ExitSaleVoidPlanner $planner,
    ) {
    }

    /**
     * @return array{can_void: bool, head_count: int, blockers: list<string>, effects: list<string>, dte_numbers: list<string>}
     *
     * @throws ExitOrderDomainException the order is not a sale that can be voided
     */
    public function __invoke(int $orderId, int $companyId): array
    {
        $order = ($this->orderOfCompany)($orderId, $companyId);
        if (!$order->canVoidSale()) {
            throw ExitOrderDomainException::invalidTransition($order->getStatus()->label(), 'anular como venta');
        }

        return $this->planner->plan($order)->toPreview();
    }
}
