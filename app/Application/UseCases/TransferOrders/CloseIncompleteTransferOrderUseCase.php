<?php

declare(strict_types=1);

namespace App\Application\UseCases\TransferOrders;

use App\Application\Services\OrderCompletionResolver;
use App\Core\Entities\TransferOrderEntity;
use App\Core\Exceptions\TransferOrderDomainException;
use App\Core\Interfaces\ITransferOrderRepository;

final class CloseIncompleteTransferOrderUseCase
{
    public function __construct(
        private readonly ITransferOrderRepository $repository,
        private readonly OrderCompletionResolver $completionResolver
    ) {
    }

    /**
     * @throws TransferOrderDomainException
     */
    public function __invoke(
        int $id,
        int $companyId,
        ?int $userId,
        string $reason,
        ?int $completedByEmployeeId = null
    ): TransferOrderEntity {
        $order = $this->repository->findById($id, $companyId) ?? throw TransferOrderDomainException::notFound();
        $pending = $order->pendingCount();

        $order->closeIncomplete($reason);
        $order->recordCompletedBy($this->completionResolver->resolve(
            $companyId,
            $completedByEmployeeId,
            $userId,
            $order->getEmployeeId()
        ));

        return $this->repository->save($order, $userId, trim($reason), ['skipped' => $pending]);
    }
}
