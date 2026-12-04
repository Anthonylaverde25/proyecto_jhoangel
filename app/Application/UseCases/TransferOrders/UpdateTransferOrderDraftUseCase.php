<?php

declare(strict_types=1);

namespace App\Application\UseCases\TransferOrders;

use App\Application\DTOs\TransferOrders\EmitTransferOrderDTO;
use App\Application\Services\TransferOrderRosterBuilder;
use App\Core\Entities\TransferOrderEntity;
use App\Core\Exceptions\TransferOrderDomainException;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\ITransferOrderRepository;

/**
 * "Guardar cambios" on a draft: replaces its destination activity, destinations and roll with
 * what the screen shows now. The source batch is the draft's and does not change.
 */
final class UpdateTransferOrderDraftUseCase
{
    public function __construct(
        private readonly ITransferOrderRepository $repository,
        private readonly TransferOrderRosterBuilder $roster,
        private readonly IEmployeeRepository $employees
    ) {
    }

    /**
     * @throws TransferOrderDomainException
     */
    public function __invoke(int $id, EmitTransferOrderDTO $dto): TransferOrderEntity
    {
        $order = $this->repository->findById($id, $dto->companyId) ?? throw TransferOrderDomainException::notFound();

        if ($order->getSourceBatchId() !== $dto->sourceBatchId) {
            throw TransferOrderDomainException::domainError('Un borrador no cambia de lote de origen.', 'SOURCE_BATCH_CHANGED');
        }

        [$destinations, $animals] = $this->roster->build($dto, $this->roster->sourceBatch($dto->sourceBatchId));

        $responsable = $dto->responsable;
        if ($dto->employeeId !== null) {
            $employee = $this->employees->findForCompany($dto->employeeId, $dto->companyId);
            if ($employee === null) {
                throw TransferOrderDomainException::domainError(
                    'El responsable no es un empleado de esta empresa.',
                    'EMPLOYEE_NOT_FOUND'
                );
            }
            $responsable = trim($employee->firstName . ' ' . $employee->lastName);
        }

        $order->updateDraft(
            $dto->destinationActivityId,
            $dto->destinationMode,
            $destinations,
            $animals,
            $dto->categoryMode,
            $dto->employeeId,
            $responsable,
            $dto->employeeIdProvided
        );

        return $this->repository->save($order, $dto->requestedByUserId);
    }
}
