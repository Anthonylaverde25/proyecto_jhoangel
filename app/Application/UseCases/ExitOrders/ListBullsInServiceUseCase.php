<?php

declare(strict_types=1);

namespace App\Application\UseCases\ExitOrders;

use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IServiceSaleRepository;

/**
 * The bulls of the company that are in a service, for the sale screen: a bull working one is away
 * from his batch, so a whole batch comes into a load without him unless he is marked.
 */
final class ListBullsInServiceUseCase
{
    public function __construct(private readonly IServiceSaleRepository $sales)
    {
    }

    /** @return list<array{caravan_id: int, order_code: string, working: bool, paddock: ?string}> */
    public function __invoke(int $companyId): array
    {
        return array_map(static fn (array $bull): array => [
            'caravan_id' => $bull['caravan_id'],
            'order_code' => $bull['order_code'],
            'working' => $bull['order_status'] === ServiceOrderStatus::APPROVED->value,
            'paddock' => $bull['paddock'],
        ], $this->sales->bullsInOrders(null, $companyId));
    }
}
