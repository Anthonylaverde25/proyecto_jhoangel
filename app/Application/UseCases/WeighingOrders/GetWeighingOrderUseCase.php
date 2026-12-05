<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeighingOrders;

use App\Core\Entities\WeighingOrderEntity;
use App\Core\Interfaces\IWeighingOrderRepository;

final class GetWeighingOrderUseCase
{
    public function __construct(
        private readonly IWeighingOrderRepository $orders,
    ) {
    }

    public function __invoke(int $id, int $companyId): ?WeighingOrderEntity
    {
        return $this->orders->findById($id, $companyId);
    }
}
