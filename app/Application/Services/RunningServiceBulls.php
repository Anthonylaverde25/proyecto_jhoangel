<?php

declare(strict_types=1);

namespace App\Application\Services;

use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\AnimalSex;
use App\Core\Enums\BatchWeightCause;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\BatchWeightService;
use App\Core\Services\BullServiceFitnessPolicy;
use App\Models\Caravan;
use App\Models\ServiceOrderHistory;
use App\Models\ServiceOrderMale;

/**
 * Bulls that enter a service already running: the repaso of an AI order and the bulls of a planned
 * order whose batch joined another service (H1). Each bull passes the same checks as at the start
 * (fitness, another active order, presence on the day); the bulls stay in their own batch.
 */
final class RunningServiceBulls
{
    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly BullServiceFitnessPolicy $fitnessPolicy,
        private readonly BullPresenceGuard $bullPresence,
        private readonly BatchWeightService $batchWeights,
    ) {
    }

    /**
     * Which bulls can enter on the day and why the others cannot, without writing anything.
     *
     * @param list<int> $maleIds
     * @return array{fit: list<array{id: int, tag: string}>, skipped: list<array{id: int, tag: string, reason: string}>}
     */
    public function assess(ServiceOrderEntity $order, array $maleIds, string $day, int $companyId): array
    {
        $fit = [];
        $skipped = [];
        $bulls = $this->bulls($maleIds, $companyId);
        $conflicts = $this->orders->findActiveOrdersByCaravans(array_keys($bulls), $companyId);

        foreach (array_values(array_unique(array_map('intval', $maleIds))) as $maleId) {
            $bull = $bulls[$maleId] ?? null;
            $tag = $bull !== null ? (string) $bull->identification : "#{$maleId}";
            try {
                if ($bull === null) {
                    throw ServiceOrderDomainException::domainError("El toro {$tag} no existe.");
                }
                $sex = $bull->sex instanceof AnimalSex ? $bull->sex->value : (string) $bull->sex;
                if ($sex !== AnimalSex::MALE->value) {
                    throw ServiceOrderDomainException::invalidAnimalSex($maleId, 'male', $sex);
                }
                if (in_array($maleId, $order->getActiveMaleCaravanIds(), true)) {
                    throw ServiceOrderDomainException::domainError("El toro {$tag} ya está en esta orden.");
                }
                if (in_array($maleId, array_map('intval', $conflicts), true)) {
                    throw ServiceOrderDomainException::domainError("El toro {$tag} ya está en otro servicio en curso.");
                }
                $this->fitnessPolicy->assertFit($maleId, $companyId, $tag);
                $this->bullPresence->assertCanJoinOn($maleId, $tag, $day, $companyId);
                $fit[] = ['id' => $maleId, 'tag' => $tag];
            } catch (ServiceOrderDomainException $e) {
                $skipped[] = ['id' => $maleId, 'tag' => $tag, 'reason' => $e->getMessage()];
            }
        }

        return ['fit' => $fit, 'skipped' => $skipped];
    }

    /**
     * Writes the bulls into the running order from the day. Call after assess(): it does not check again.
     *
     * @param list<int> $maleIds
     */
    public function add(ServiceOrderEntity $order, array $maleIds, string $day, int $companyId, int $userId, string $reason): void
    {
        if ($maleIds === []) {
            return;
        }
        $bulls = $this->bulls($maleIds, $companyId);
        foreach ($maleIds as $maleId) {
            $bull = $bulls[$maleId];
            ServiceOrderMale::create([
                'company_id'                     => $companyId,
                'service_order_id'               => $order->getId(),
                'male_caravan_id'                => $maleId,
                'joined_at'                      => $day,
                'snapshot_scrotal_circumference' => $bull->bullHealthEvaluation?->scrotal_circumference_cm,
                'sanitary_status_at_entry'       => $this->fitnessPolicy->assertFit($maleId, $companyId, (string) $bull->identification)?->value,
                'service_capacity'               => 'HIGH',
                'status'                         => 'ACTIVE',
            ]);
        }

        // The bulls stay in their batch but stop counting in its measures while they serve (P19).
        foreach (array_unique(array_filter(array_map(static fn (int $id) => $bulls[$id]->batch_id, $maleIds))) as $batchId) {
            $this->batchWeights->recalculateBatchWeight((int) $batchId, BatchWeightCause::MOVEMENT_OUT);
        }

        ServiceOrderHistory::create([
            'company_id'       => $companyId,
            'service_order_id' => $order->getId(),
            'action_user_id'   => $userId,
            'from_status'      => ServiceOrderStatus::APPROVED->value,
            'to_status'        => ServiceOrderStatus::APPROVED->value,
            'action_reason'    => $reason,
        ]);
    }

    /**
     * @param list<int> $maleIds
     * @return array<int, Caravan>
     */
    private function bulls(array $maleIds, int $companyId): array
    {
        return Caravan::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', $maleIds)
            ->with('bullHealthEvaluation')
            ->get()
            ->keyBy('id')
            ->all();
    }
}
