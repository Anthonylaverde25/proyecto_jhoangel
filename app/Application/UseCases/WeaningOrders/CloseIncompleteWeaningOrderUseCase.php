<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Application\Services\OrderCompletionResolver;
use App\Application\Services\WeaningDeviationRecorder;
use App\Core\Entities\WeaningOrderEntity;
use App\Core\Exceptions\EntryOrderDomainException;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Interfaces\IWeaningOrderRepository;

/**
 * Done, knowing some calves were not weaned with it: the pending ones are recorded as skipped and
 * stop being committed. Each of them is recorded as a deviation from the plan, for the audit.
 */
final class CloseIncompleteWeaningOrderUseCase
{
    public function __construct(
        private readonly IWeaningOrderRepository $repository,
        private readonly WeaningDeviationRecorder $deviations,
        private readonly OrderCompletionResolver $completionResolver
    ) {
    }

    /**
     * @throws WeaningOrderDomainException
     */
    public function __invoke(
        int $id,
        int $companyId,
        ?int $userId,
        string $reason,
        ?int $completedByEmployeeId = null
    ): WeaningOrderEntity {
        $order = $this->repository->findById($id, $companyId) ?? throw WeaningOrderDomainException::notFound();
        $pending = $order->pendingAnimals();

        $order->closeIncomplete($reason);
        try {
            $order->recordCompletedBy($this->completionResolver->resolve(
                $companyId,
                $completedByEmployeeId,
                $userId,
                $order->getEmployeeId()
            ));
        } catch (EntryOrderDomainException $e) {
            throw WeaningOrderDomainException::domainError($e->getMessage(), $e->getErrorCode());
        }

        $saved = $this->repository->save($order, $userId, trim($reason), ['skipped' => count($pending)]);
        $this->deviations->notWeaned($saved, $pending, $reason, $userId);

        return $saved;
    }
}
