<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * Suggested re-checks: every final empty scanned before an early pregnancy is detectable (her
 * last day with the bull + 45), across the orders whose tacto is open. One row per vientre, with
 * the day from which she can be scanned again and whether that day has come.
 */
final class ListEmptiesToConfirmUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly GetServiceOrderDiagnosisUseCase $getDiagnosis,
    ) {
    }

    /**
     * @return list<array{order_id: int, code: string, batch_name: ?string, caravan_id: int, identification: string, current_batch_name: ?string, diagnosed_at: ?string, confirm_from: string, ready: bool}>
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $companyId, ?int $orderId = null): array
    {
        $today = date('Y-m-d');
        $ids = $orderId !== null ? [$orderId] : $this->orders->findOpenOrderIdsHoldingFemales(null, $companyId);
        $rows = [];

        foreach ($ids as $id) {
            $detail = ($this->getDiagnosis)($id, $companyId);
            if (!ServiceOrderStatus::from((string) $detail['status'])->acceptsDiagnosis()) {
                continue;
            }
            foreach ($detail['females'] as $female) {
                if (!($female['is_empty_to_confirm'] ?? false)) {
                    continue;
                }
                $rows[] = [
                    'order_id' => (int) $detail['order_id'],
                    'code' => (string) $detail['code'],
                    'batch_name' => $detail['batch_name'],
                    'caravan_id' => (int) $female['female_caravan_id'],
                    'identification' => (string) $female['identification'],
                    'current_batch_name' => $female['current_batch_name'] ?? null,
                    'diagnosed_at' => $female['diagnosed_at'] ?? null,
                    'confirm_from' => (string) $female['empty_confirm_from'],
                    'ready' => (string) $female['empty_confirm_from'] <= $today,
                ];
            }
        }

        usort($rows, static fn (array $a, array $b): int => [$a['confirm_from'], $a['identification']] <=> [$b['confirm_from'], $b['identification']]);

        return $rows;
    }
}
