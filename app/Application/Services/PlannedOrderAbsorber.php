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
 * - Every batch of the planned order joins the running one → the planned order is cancelled and
 *   its bulls enter the running service, each one only if it can (fitness, another service,
 *   presence on the day); the ones that cannot are told.
 * - The planned order still has batches that do not join → it only loses this batch; it stays
 *   planned for the rest, with its bulls.
 *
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
     * @return list<array{order_id: int, code: string, action: string, remaining_batch_ids: list<int>, bulls: list<array{id: int, tag: string}>, skipped_bulls: list<array{id: int, tag: string, reason: string}>}>
     */
    public function preview(int $batchId, ?ServiceOrderEntity $running, array $joining, string $day, int $companyId, bool $withBulls = true): array
    {
        $plans = [];
        foreach ($this->orders->findPlannedOrderIdsServingBatch($batchId, $companyId) as $plannedId) {
            $planned = $this->orders->findById($plannedId, $companyId);
            if ($planned === null || ($running !== null && $plannedId === $running->getId())) {
                continue;
            }
            $covered = array_merge($joining, [$batchId], $running !== null ? $this->orders->servedBatchIdsOf((int) $running->getId()) : []);
            $remaining = array_values(array_diff($this->orders->servedBatchIdsOf($plannedId), $covered));
            $cancel = $remaining === [];
            $assessed = $cancel && $withBulls && $running !== null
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
     * One sentence per planned order, for the move preview (future) and the novedad (past).
     *
     * @param list<array<string, mixed>> $plans
     */
    public static function describe(array $plans, string $batchName, bool $future = false): string
    {
        $parts = [];
        foreach ($plans as $plan) {
            if ($plan['action'] === self::DROP_BATCH) {
                $parts[] = $future
                    ? "{$batchName} sale de la planificada {$plan['code']}, que sigue para sus otros lotes."
                    : "{$batchName} salió de la planificada {$plan['code']}, que sigue para sus otros lotes.";
                continue;
            }
            $tags = implode(', ', array_column($plan['bulls'], 'tag'));
            $text = $future ? "La planificada {$plan['code']} se cancela" : "La planificada {$plan['code']} se canceló";
            if ($tags !== '') {
                $text .= $future ? " y sus toros entran al servicio: {$tags}" : " y sus toros entraron al servicio: {$tags}";
            }
            $text .= '.';
            foreach ($plan['skipped_bulls'] as $bull) {
                $text .= " {$bull['tag']} no " . ($future ? 'entra' : 'entró') . ": {$bull['reason']}";
            }
            $parts[] = $text;
        }

        return implode(' ', $parts);
    }

    /**
     * Carries the rule out; call inside the move's transaction, after the batch joined.
     *
     * @param list<int> $joining
     * @param bool $withBulls false when a service starts: its bulls were picked by the user
     * @return list<array<string, mixed>> what was done, as preview() describes it
     */
    public function absorb(int $batchId, string $batchName, ServiceOrderEntity $running, array $joining, string $day, int $companyId, ?int $userId, bool $withBulls = true): array
    {
        $plans = $this->preview($batchId, $running, $joining, $day, $companyId, $withBulls);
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

            $fit = array_column($plan['bulls'], 'id');
            if ($fit !== []) {
                $tags = implode(', ', array_column($plan['bulls'], 'tag'));
                $this->bulls->add($running, $fit, $day, $companyId, $actor, "Toros de la planificada {$plan['code']} ingresados el {$date} con {$batchName}: {$tags}");
            }
        }

        return $plans;
    }
}
