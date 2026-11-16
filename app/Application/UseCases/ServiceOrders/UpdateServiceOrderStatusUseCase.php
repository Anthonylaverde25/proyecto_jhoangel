<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Access\Permission;
use App\Core\Exceptions\AccessDeniedException;
use App\Core\Interfaces\IAccessControl;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderInseminationRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Enums\BatchWeightCause;
use App\Core\Services\BatchWeightService;
use Illuminate\Support\Facades\DB;

final class UpdateServiceOrderStatusUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $repository,
        private readonly BatchWeightService $batchWeightService,
        private readonly IServiceOrderInseminationRepository $inseminations,
        private readonly IAccessControl $access,
        private readonly VoidServiceOrderUseCase $voidOrder,
    ) {
    }

    /**
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $id, int $companyId, int $userId, ServiceOrderStatus $newStatus): ServiceOrderEntity
    {
        $entity = $this->repository->findById($id, $companyId);
        if ($entity === null) {
            throw ServiceOrderDomainException::domainError("Service order not found");
        }

        $wasApproved = $entity->getStatus() === ServiceOrderStatus::APPROVED;

        // Discarding a service that never started (draft, planned) is operating it; cancelling or
        // rejecting one that did is voiding it (breeding.services.void, not the foreman).
        $cuts = in_array($newStatus, [ServiceOrderStatus::CANCELLED, ServiceOrderStatus::REJECTED], true);
        $started = !in_array($entity->getStatus(), [ServiceOrderStatus::DRAFT, ServiceOrderStatus::PLANNED], true);
        if ($cuts && $started && !$this->access->can(Permission::BREEDING_SERVICES_VOID)) {
            throw AccessDeniedException::missing(
                [Permission::BREEDING_SERVICES_VOID],
                'Cancelar un servicio en curso es del dueño o del administrador.'
            );
        }

        // A started order is not just relabelled: it is voided, which undoes the trip of its bulls.
        if ($cuts && $started) {
            return ($this->voidOrder)($id, $companyId, $userId, 'Anulada desde el cambio de estado.');
        }

        return DB::transaction(function () use ($entity, $companyId, $userId, $newStatus, $wasApproved): ServiceOrderEntity {
            $liveInseminations = $entity->isInsemination() ? $this->inseminations->liveCountByOrder((int) $entity->getId()) : 0;
            $entity->changeStatus($newStatus, $userId, $liveInseminations);
            $savedEntity = $this->repository->save($entity, $userId, 'Status updated via administrative patch');

            // On approval only the bulls enter the serviced batch: the females already are there.
            if ($newStatus === ServiceOrderStatus::APPROVED && !$wasApproved) {
                $donorBatchIds = $this->repository->moveBullsToBatch(
                    $entity->getMaleCaravanIds(),
                    $entity->getBatchId(),
                    $companyId,
                    (string) $entity->getActualStartDate(),
                    $entity->getCode()
                );
                foreach ($donorBatchIds as $donorBatchId) {
                    $this->batchWeightService->recalculateBatchWeight($donorBatchId, BatchWeightCause::MOVEMENT_OUT);
                }
                // Only a bull that already lived here changes the herd: he stops being part of it.
                $this->batchWeightService->recalculateServicedBatch($entity->getBatchId(), BatchWeightCause::MOVEMENT_OUT);
            }

            // The order stopped running with its bulls still here: they are part of the herd again.
            if ($wasApproved && $newStatus !== ServiceOrderStatus::APPROVED) {
                $this->batchWeightService->recalculateServicedBatch($entity->getBatchId(), BatchWeightCause::MOVEMENT_IN);
            }

            return $savedEntity;
        });
    }
}
