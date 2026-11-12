<?php

declare(strict_types=1);

namespace App\Application\UseCases\TransferOrders;

use App\Application\DTOs\TransferOrders\EmitTransferOrderDTO;
use App\Application\Services\TransferOrderFactory;
use App\Core\Entities\TransferOrderEntity;
use App\Core\Enums\TransferOrderKind;
use App\Core\Exceptions\TransferOrderDomainException;

/**
 * Creates a transfer order: a draft by default ("Guardar borrador"), or already issued ("Crear y
 * emitir orden"). The code is assigned either way, so a draft can be found in the list.
 *
 * A source batch may hold several open orders at once (one per destination activity, or work
 * split over days). What can never happen is an animal in two open orders: an issued order checks
 * it for its animals (TransferOrderFactory), against transfer and weaning orders alike.
 */
final class CreateTransferOrderUseCase
{
    public function __construct(
        private readonly TransferOrderFactory $factory
    ) {
    }

    /**
     * @throws TransferOrderDomainException
     */
    public function __invoke(EmitTransferOrderDTO $dto): TransferOrderEntity
    {
        return $this->factory->create(
            $dto,
            TransferOrderKind::PLANNED,
            $dto->issue ? 'Orden emitida desde la pantalla de transferencia' : 'Borrador guardado desde la pantalla de transferencia'
        );
    }
}
