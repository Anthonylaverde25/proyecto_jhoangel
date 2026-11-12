<?php

declare(strict_types=1);

namespace App\Application\UseCases\TransferOrders;

use App\Application\DTOs\TransferOrders\EmitTransferOrderDTO;
use App\Core\Entities\TransferOrderEntity;
use App\Core\Exceptions\TransferOrderDomainException;
use Illuminate\Support\Facades\DB;

/**
 * Creates the orders of one decision together: "Emitir orden" on a transfer that sends the animals
 * of a batch to several activities is one order per destination activity, and they are born all or
 * none. If one of them is refused, none is left behind for the operator to clean up.
 *
 * The orders check each other like any other open order: an animal in two of them is refused.
 */
final class CreateTransferOrdersUseCase
{
    public function __construct(
        private readonly CreateTransferOrderUseCase $create
    ) {
    }

    /**
     * @param list<EmitTransferOrderDTO> $dtos
     * @return list<TransferOrderEntity>
     *
     * @throws TransferOrderDomainException
     */
    public function __invoke(array $dtos): array
    {
        return DB::transaction(fn (): array => array_map(
            fn (EmitTransferOrderDTO $dto): TransferOrderEntity => ($this->create)($dto),
            $dtos
        ));
    }
}
