<?php

declare(strict_types=1);

namespace App\Application\UseCases\EntryOrders;

use App\Application\Services\OrderCompletionResolver;
use App\Core\Entities\EntryOrderEntity;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Interfaces\IEntryOrderRepository;

/**
 * No more will come: the seller will not send the remaining DTEs, or the caravans still in transit
 * will not arrive (a death on the road, a rejected animal). Those become missing, with an incident.
 * The reason is mandatory.
 */
final class CloseIncompleteEntryOrderUseCase
{
    public function __construct(
        private readonly IEntryOrderRepository $repository,
        private readonly OrderCompletionResolver $completionResolver
    ) {
    }

    /**
     * @throws EntryOrderDomainException
     */
    public function __invoke(
        int $id,
        int $companyId,
        ?int $userId,
        string $reason,
        ?int $completedByEmployeeId = null
    ): EntryOrderEntity {
        $order = $this->repository->findById($id, $companyId) ?? throw EntryOrderDomainException::notFound();

        $order->closeIncomplete($reason, $userId);

        $completedBy = $this->completionResolver->resolve(
            $companyId,
            $completedByEmployeeId,
            $userId,
            $order->getEmployeeId()
        );
        $order->recordCompletedBy($completedBy);

        return $this->repository->save($order, $userId, $order->getClosingReason());
    }
}
