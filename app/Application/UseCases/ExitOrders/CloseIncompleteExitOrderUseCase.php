<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Application\Services\OrderCompletionResolver;
use App\Core\Entities\ExitOrderEntity;
use App\Core\Interfaces\IExitOrderRepository;
use Illuminate\Support\Facades\DB;

/** Closes a partly executed order: the pending animals did not leave and are free again. */
final class CloseIncompleteExitOrderUseCase
{
    public function __construct(
        private readonly IExitOrderRepository $orders,
        private readonly ExitOrderOfCompany $orderOfCompany,
        private readonly OrderCompletionResolver $completionResolver,
    ) {
    }

    public function __invoke(
        int $orderId,
        string $reason,
        int $companyId,
        ?int $userId,
        ?int $completedByEmployeeId = null,
    ): ExitOrderEntity {
        return DB::transaction(function () use ($orderId, $reason, $companyId, $userId, $completedByEmployeeId): ExitOrderEntity {
            $order = ($this->orderOfCompany)($orderId, $companyId);
            $pending = $order->pendingCount();
            $order->closeIncomplete($reason);
            $order->recordCompletedBy($this->completionResolver->resolve(
                $companyId,
                $completedByEmployeeId,
                $userId,
                $order->getEmployeeId()
            ));

            return $this->orders->save($order, $userId, $reason, ['skipped' => $pending]);
        });
    }
}
