<?php

declare(strict_types=1);

namespace App\Application\UseCases\WeaningOrders;

use App\Core\Interfaces\IWeaningOrderRepository;

/**
 * Calves weaned with the declaration that they were not weighed and still in time to give their
 * weaning weight: no weighing since their weaning, within the days the 205-day adjustment allows.
 * Derived on every read: weighing the calf, by any path, takes it off the list.
 */
final class ListPendingWeaningWeightsUseCase
{
    public function __construct(private readonly IWeaningOrderRepository $orders)
    {
    }

    /**
     * @return array{late_weight_days: int, calves: list<array<string, mixed>>}
     */
    public function __invoke(int $companyId, ?int $orderId = null): array
    {
        $days = self::lateWeightDays();
        $today = new \DateTimeImmutable('today');

        $calves = array_map(static fn (array $calf): array => [
            ...$calf,
            'weigh_by' => (new \DateTimeImmutable($calf['weaned_on']))->modify("+{$days} days")->format('Y-m-d'),
            'days_left' => (int) $today->diff((new \DateTimeImmutable($calf['weaned_on']))->modify("+{$days} days"))->format('%r%a'),
        ], $this->orders->findPendingWeaningWeights($companyId, $today->modify("-{$days} days")->format('Y-m-d'), $orderId));

        return ['late_weight_days' => $days, 'calves' => $calves];
    }

    public static function lateWeightDays(): int
    {
        return (int) config('livestock.weaning.late_weight_days', 30);
    }
}
