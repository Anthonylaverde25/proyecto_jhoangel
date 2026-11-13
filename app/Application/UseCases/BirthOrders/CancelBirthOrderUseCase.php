<?php

declare(strict_types=1);

namespace App\Application\UseCases\BirthOrders;

use App\Core\Entities\BirthOrderEntity;
use App\Core\Exceptions\BirthOrderDomainException;
use App\Core\Access\Permission;
use App\Core\Enums\TransferOrderStatus;
use App\Core\Exceptions\AccessDeniedException;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\IBirthOrderRepository;

/**
 * Cancels an order nothing was executed against: discarding a draft (reason optional) or cancelling
 * an issued order (reason required).
 */
final class CancelBirthOrderUseCase
{
    public function __construct(
        private readonly IBirthOrderRepository $repository,
        private readonly IAccessControl $access,
    ) {
    }

    /**
     * @throws BirthOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, ?string $reason): BirthOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw BirthOrderDomainException::notFound();

        // Discarding a draft is preparing it; cancelling an issued order is voiding it (not the foreman).
        if ($order->getStatus() !== TransferOrderStatus::DRAFT && !$this->access->can(Permission::BREEDING_BIRTHS_VOID)) {
            throw AccessDeniedException::missing(
                [Permission::BREEDING_BIRTHS_VOID],
                'Anular una orden de parición emitida es del dueño o del administrador. Un borrador sí lo podés descartar.'
            );
        }

        $order->cancel($reason);

        return $this->repository->save($order, $userId, $order->getClosingReason());
    }
}
