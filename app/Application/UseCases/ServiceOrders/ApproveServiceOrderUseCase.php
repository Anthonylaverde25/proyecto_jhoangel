<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Application\Services\ServiceOrderPlacement;
use App\Core\ValueObjects\ServicePlaceChoice;
use Illuminate\Support\Facades\DB;

final class ApproveServiceOrderUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $repository,
        private readonly ServiceOrderPlacement $placement
    ) {
    }

    /**
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $id, int $companyId, int $userId, bool $approve, ?string $reason = null): ServiceOrderEntity
    {
        $entity = $this->repository->findById($id, $companyId);
        if ($entity === null) {
            throw ServiceOrderDomainException::domainError("Service order not found");
        }

        if ($approve) {
            $servedBatchIds = $this->repository->servedBatchIdsOf($id);
            foreach ($servedBatchIds as $batchId) {
                $unclosed = $this->repository->findUnclosedOrderOnBatch($batchId, $id);
                if ($unclosed !== null) {
                    throw ServiceOrderDomainException::domainError(
                        "El lote tiene la orden {$unclosed['code']} sin cerrar: cerrala antes de aprobar {$entity->getCode()}."
                    );
                }
            }

            return DB::transaction(function () use ($entity, $companyId, $userId, $reason, $servedBatchIds): ServiceOrderEntity {
                $entity->approve($userId);
                $savedEntity = $this->repository->save($entity, $userId, $reason);

                // The order takes its place; the bulls stay in their batch.
                $this->placement->place((int) $entity->getId(), $companyId, $servedBatchIds, (string) $entity->getActualStartDate(), !$entity->isInsemination(), ServicePlaceChoice::whereTheBatchIs(), $userId);
                $this->placement->bullsWentOut($entity->getMaleCaravanIds(), $companyId);

                return $savedEntity;
            });
        } else {
            $entity->reject($userId, $reason ?? "Rejected during approval");
            return $this->repository->save($entity, $userId, $reason);
        }
    }
}
