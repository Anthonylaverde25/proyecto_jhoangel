<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\Services\AiServiceOrderClosingPolicy;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\ServiceClosureBullAction;
use App\Application\Services\BreedingStepReview;
use App\Application\Services\ConceptionOriginReview;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderRepository;

/**
 * What closing a service order on a given day would leave and which decisions it needs, before
 * anything is written: the figures as of that day, the vientres still pending, the bulls still in
 * the batch and the non-pregnant females that would stay in it.
 */
final class PreviewServiceOrderClosingUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $serviceOrderRepository,
        private readonly AiServiceOrderClosingPolicy $policy,
        private readonly ConceptionOriginReview $conceptionOrigins,
        private readonly BreedingStepReview $breedingSteps
    ) {
    }

    /**
     * @param array<int, array{is_pregnant: bool, months: ?float}> $loading verdicts that come with the closing, by female
     * @return array<string, mixed>
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $orderId, int $companyId, string $closingDate, array $loading = []): array
    {
        $order = $this->serviceOrderRepository->findById($orderId, $companyId)
            ?? throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');

        $tags = [];
        foreach ($this->serviceOrderRepository->getDiagnosisDetail($orderId, $companyId)['females'] as $female) {
            $tags[(int) $female['female_caravan_id']] = (string) $female['identification'];
        }
        $named = static fn (array $ids): array => array_map(
            static fn (int $id): array => ['caravan_id' => $id, 'identification' => $tags[$id] ?? (string) $id],
            array_values($ids)
        );

        $summary = $order->getDiagnosisSummary($closingDate);
        $needsBullDecision = $this->policy->needsBullDecision($order);

        $bulls = [];
        if ($needsBullDecision) {
            $active = $order->getActiveMaleCaravanIds();
            foreach ($order->getMaleDetails() as $male) {
                if (in_array((int) $male['male_caravan_id'], $active, true)) {
                    $bulls[] = ['caravan_id' => (int) $male['male_caravan_id'], 'identification' => $male['identification']];
                }
            }
        }

        $figures = $summary->toArray();
        unset($figures['pending_female_ids'], $figures['provisional_empty_female_ids'], $figures['empty_to_confirm_female_ids']);

        return [
            'order_id' => $orderId,
            'code' => $order->getCode(),
            'batch_name' => $order->getServedBatchesLabel(),
            'batches' => $order->getServedBatches(),
            'status' => $order->getStatus()->value,
            'service_method' => $order->getServiceMethod()->value,
            'closing_date' => $closingDate,
            'summary' => $figures,
            'pending' => $named($summary->getPendingFemaleIds()),
            // Empties scanned before an early pregnancy is detectable: re-check them or close anyway.
            'empties_to_confirm' => $named($summary->toArray()['empty_to_confirm_female_ids']),
            'blocker' => $this->policy->blocker($order, $summary->pendingCount())
                ?? $order->closingDayProblem($closingDate, array_keys($loading)),
            // Pregnant ones that were with other bulls before: when it happened is the user's word.
            'conception_questions' => $this->conceptionOrigins->questions($order, $loading, $closingDate),
            // Pregnant ones in Recría batches: how they become Cría is the user's word.
            'breeding_questions' => $this->breedingSteps->questionsForClosing($order, $loading),
            'needs_bull_decision' => $needsBullDecision,
            'bulls_in_batch' => $bulls,
            'bull_actions' => $needsBullDecision ? array_map(static fn (ServiceClosureBullAction $a): string => $a->value, ServiceClosureBullAction::cases()) : [],
            'empties_in_service_batch' => $named($this->serviceOrderRepository->findNonPregnantFemalesWithBulls(
                $orderId,
                [FemaleReproductiveVerdict::EMPTY->value]
            )),
            // Every female that is not pregnant and would stay with the bulls if they do not leave now.
            'non_pregnant_in_service_batch' => $named($this->serviceOrderRepository->findNonPregnantFemalesWithBulls($orderId)),
        ];
    }
}
