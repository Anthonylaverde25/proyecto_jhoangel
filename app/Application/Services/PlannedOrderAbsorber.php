<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * A batch with a planned service joins a service already running (H1, user's decision 10/12):
 * the plan gives way to what is happening.
 *
 * - Every batch of the planned order joins the running one → the planned order is cancelled. Each of
 *   its bulls enters the running service only if the user says so and it can (fitness, another
 *   service, presence on the day).
 * - The planned order still has batches that do not join → it only loses this batch; it stays
 *   planned for the rest, with its bulls.
 *
 * A batch left with the bulls without planning it keeps its plan: never call it for one.
 * preview() and absorb() share the rule, so the move preview says exactly what the write does.
 */
final class PlannedOrderAbsorber
{
    public const CANCEL = 'CANCEL';
    public const DROP_BATCH = 'DROP_BATCH';

    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly RunningServiceBulls $bulls,
    ) {
    }

    /**
     * @param ServiceOrderEntity|null $running null while the service is being started: the plan is
     *        described without bulls (the user picks them in the start)
     * @param list<int> $joining every batch joining the running order in this operation
     * @param int|null $startingOrderId the planned order being started, which gives nothing up
     * @return list<array{order_id: int, code: string, action: string, remaining_batch_ids: list<int>, bulls: list<array{id: int, tag: string}>, skipped_bulls: list<array{id: int, tag: string, reason: string}>}>
     */
    public function preview(int $batchId, ?ServiceOrderEntity $running, array $joining, string $day, int $companyId, ?int $startingOrderId = null): array
    {
        $plans = [];
        foreach ($this->orders->findPlannedOrderIdsServingBatch($batchId, $companyId) as $plannedId) {
            $planned = $this->orders->findById($plannedId, $companyId);
            if ($planned === null || $plannedId === $startingOrderId || ($running !== null && $plannedId === $running->getId())) {
                continue;
            }
            $covered = array_merge($joining, [$batchId], $running !== null ? $this->orders->servedBatchIdsOf((int) $running->getId()) : []);
            $remaining = array_values(array_diff($this->orders->servedBatchIdsOf($plannedId), $covered));
            $cancel = $remaining === [];
            $assessed = $cancel && $running !== null
                ? $this->bulls->assess($running, array_values(array_diff($planned->getMaleCaravanIds(), $running->getActiveMaleCaravanIds())), $day, $companyId)
                : ['fit' => [], 'skipped' => []];

            $plans[] = [
                'order_id' => $plannedId,
                'code' => $planned->getCode(),
                'action' => $cancel ? self::CANCEL : self::DROP_BATCH,
                'remaining_batch_ids' => $remaining,
                'bulls' => $assessed['fit'],
                'skipped_bulls' => $assessed['skipped'],
            ];
        }

        return $plans;
    }

    /**
     * Carries the rule out; call inside the move's transaction, after the batch joined.
     *
     * @param list<int> $joining
     * @param list<int> $bullsGoing the planned bulls the user sends with their batches; the others stay out
     */
    public function absorb(int $batchId, string $batchName, ServiceOrderEntity $running, array $joining, string $day, int $companyId, ?int $userId, array $bullsGoing = []): void
    {
        $plans = $this->preview($batchId, $running, $joining, $day, $companyId);
        $date = date('d/m/Y', (int) strtotime($day));

        foreach ($plans as $plan) {
            if ($plan['action'] === self::DROP_BATCH) {
                $this->orders->dropBatchFromPlanned($plan['order_id'], $batchId, $companyId);
                continue;
            }

            $planned = $this->orders->findById($plan['order_id'], $companyId);
            if ($planned === null || $planned->getStatus() !== ServiceOrderStatus::PLANNED) {
                continue;
            }
            $actor = $userId ?? $planned->getRequestedByUserId() ?? $running->getRequestedByUserId();
            if ($actor === null) {
                continue;
            }
            $planned->changeStatus(ServiceOrderStatus::CANCELLED, $actor);
            $this->orders->save($planned, $actor, "Cancelada: {$batchName} se sumó al servicio {$running->getCode()} el {$date}.");

            $going = array_values(array_filter($plan['bulls'], static fn (array $bull): bool => in_array($bull['id'], $bullsGoing, true)));
            if ($going !== []) {
                $tags = implode(', ', array_column($going, 'tag'));
                $this->bulls->add($running, array_column($going, 'id'), $day, $companyId, $actor, "Toros de la planificada {$plan['code']} ingresados el {$date} con {$batchName}: {$tags}");
            }
        }
    }
}
