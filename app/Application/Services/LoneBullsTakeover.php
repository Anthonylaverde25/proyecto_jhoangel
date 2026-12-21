<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * Bulls whose order ended its service with them still in the paddock (its last females left) can
 * be taken by a new order. Taking them withdraws the old order's torada on the new start day (a
 * handover, not an overlap): the old order goes on to its tacto and the bulls never leave their
 * batch. Must run inside the caller's transaction.
 */
final class LoneBullsTakeover
{
    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly ServiceBullWithdrawal $withdrawal,
        private readonly IServiceOrderIncidentRepository $incidents,
    ) {
    }

    /**
     * Among these bulls, those an ended order still holds: bull id => that order's id.
     *
     * @param list<int> $bullIds
     * @return array<int, int>
     */
    public function takeable(array $bullIds, int $companyId): array
    {
        $takeable = [];
        $alone = [];
        foreach ($this->orders->findBullsInActiveOrders($companyId) as $row) {
            if (!in_array($row['caravan_id'], $bullIds, true)) {
                continue;
            }
            $orderId = $row['order_id'];
            $alone[$orderId] ??= $this->orders->findById($orderId, $companyId)?->getBullsLeftAlone() !== null;
            if ($alone[$orderId]) {
                $takeable[$row['caravan_id']] = $orderId;
            }
        }

        return $takeable;
    }

    /**
     * The new order cannot start before the day the old service ended.
     *
     * @param array<int, int> $takeable
     *
     * @throws ServiceOrderDomainException
     */
    public function assertCanTakeOn(array $takeable, string $day, int $companyId): void
    {
        foreach (array_unique(array_values($takeable)) as $orderId) {
            $order = $this->orders->findById($orderId, $companyId);
            $endedOn = $order?->getBullsLeftAlone()['ended_on'] ?? null;
            if ($endedOn !== null && substr($day, 0, 10) < $endedOn) {
                throw ServiceOrderDomainException::domainError(
                    "Los toros de {$order->getCode()} sirvieron en esa orden hasta el " . date('d/m/Y', (int) strtotime($endedOn))
                    . ': la orden nueva arranca ese día o después.'
                );
            }
        }
    }

    /**
     * Withdraws the torada of each old order on the new order's start day.
     *
     * @param array<int, int> $takeable
     */
    public function handOver(array $takeable, string $day, string $newCode, int $companyId, int $userId): void
    {
        $label = date('d/m/Y', (int) strtotime($day));
        foreach (array_unique(array_values($takeable)) as $orderId) {
            $order = $this->orders->findById($orderId, $companyId);
            $paddockId = $order?->getBullsLeftAlone()['paddock_id'] ?? null;
            if ($order === null) {
                continue;
            }
            $count = $this->withdrawal->withdraw($orderId, $companyId, $order->getCode(), $day, [], null, "los tomó la orden {$newCode}");
            $fresh = $this->orders->findById($orderId, $companyId);
            $fresh?->withdrawBulls($day, "Los toros pasaron a {$newCode} el {$label}.");
            if ($fresh !== null) {
                $this->orders->save($fresh, $userId, "Retiro de torada ({$count} reproductores): los tomó la orden nueva {$newCode} el {$label}. La orden sigue abierta hasta completar el diagnóstico de gestación.");
            }
            // The crossing raised when females met these lone bulls is now a service.
            if ($paddockId !== null) {
                $incidentId = $this->incidents->openInPaddock($companyId, $paddockId, ServiceOrderIncidentType::UNPLANNED_CROSSING);
                if ($incidentId !== null) {
                    $this->incidents->resolve($incidentId, "Los toros de {$order->getCode()} pasaron a la orden nueva {$newCode} el {$label}.", $userId);
                }
            }
        }
    }
}
