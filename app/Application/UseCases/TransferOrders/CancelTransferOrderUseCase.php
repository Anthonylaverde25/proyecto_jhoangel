<?php

declare(strict_types=1);

namespace App\Application\UseCases\TransferOrders;

use App\Core\Access\Permission;
use App\Core\Entities\TransferOrderEntity;
use App\Core\Enums\TransferOrderStatus;
use App\Core\Exceptions\AccessDeniedException;
use App\Core\Exceptions\TransferOrderDomainException;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ITransferOrderRepository;

/**
 * Cancels an order nothing was executed against: discarding a draft (reason optional) or
 * cancelling an issued order (reason required). It is also what "Anular y volver a armar" does:
 * the order is gone with its reason on record, and the screen goes back to editing.
 *
 * Discarding a draft is part of preparing it (herd.transfers.write, checked on the route).
 * Cancelling an issued order is voiding it: herd.transfers.void, which the foreman does not hold.
 */
final class CancelTransferOrderUseCase
{
    public function __construct(
        private readonly ITransferOrderRepository $repository,
        private readonly IAccessControl $access,
    ) {
    }

    /**
     * @throws TransferOrderDomainException
     */
    public function __invoke(int $id, int $companyId, ?int $userId, ?string $reason): TransferOrderEntity
    {
        $order = $this->repository->findById($id, $companyId) ?? throw TransferOrderDomainException::notFound();

        if ($order->getStatus() !== TransferOrderStatus::DRAFT && !$this->access->can(Permission::HERD_TRANSFERS_VOID)) {
            throw AccessDeniedException::missing(
                [Permission::HERD_TRANSFERS_VOID],
                'Anular una orden emitida es del dueño o del administrador. Un borrador sí lo podés descartar.'
            );
        }

        $order->cancel($reason);

        return $this->repository->save($order, $userId, $order->getClosingReason());
    }
}
