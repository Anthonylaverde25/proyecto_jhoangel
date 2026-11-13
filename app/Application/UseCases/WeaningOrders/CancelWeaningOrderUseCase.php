<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Core\Entities\WeaningOrderEntity;
use App\Core\Exceptions\WeaningOrderDomainException;
use App\Core\Access\Permission;
use App\Core\Enums\TransferOrderStatus;
use App\Core\Exceptions\AccessDeniedException;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\IWeaningOrderRepository;

/**
 * Cancels an order nothing was executed against: discarding a draft (reason optional) or cancelling
 * an issued order (reason required).
 */
final class CancelWeaningOrderUseCase
{
    public function __construct(
        private readonly IWeaningOrderRepository $repository,
        private readonly IAccessControl $access,
    ) {
    }

    /**
     * @throws WeaningOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, ?string $reason): WeaningOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw WeaningOrderDomainException::notFound();

        // Discarding a draft is preparing it; cancelling an issued order is voiding it (not the foreman).
        if ($order->getStatus() !== TransferOrderStatus::DRAFT && !$this->access->can(Permission::BREEDING_WEANING_VOID)) {
            throw AccessDeniedException::missing(
                [Permission::BREEDING_WEANING_VOID],
                'Anular una orden de destete emitida es del dueño o del administrador. Un borrador sí lo podés descartar.'
            );
        }

        $order->cancel($reason);

        return $this->repository->save($order, $userId, $order->getClosingReason());
    }
}
