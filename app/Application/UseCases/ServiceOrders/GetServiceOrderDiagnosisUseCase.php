<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\Services\AiServiceOrderClosingPolicy;
use App\Application\Services\PostpartumRestOutcome;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\GestationStage;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Core\Interfaces\IServiceOrderInseminationRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\AiSireSuggestion;
use App\Core\Services\EmptyVerdictValidity;

/**
 * Everything the diagnosis screens need about an order: summary, rounds, every female with her
 * current and previous verdict, and the incidents.
 */
final class GetServiceOrderDiagnosisUseCase
{
    public function __construct(
        private readonly IServiceOrderRepository $serviceOrderRepository,
        private readonly IServiceOrderIncidentRepository $incidentRepository,
        private readonly AiServiceOrderClosingPolicy $aiClosingPolicy,
        private readonly IServiceOrderInseminationRepository $inseminations,
        private readonly PostpartumRestOutcome $postpartumRest
    ) {
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(int $orderId, int $companyId): array
    {
        $order = $this->serviceOrderRepository->findById($orderId, $companyId);
        if ($order === null) {
            throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');
        }

        $detail = $this->serviceOrderRepository->getDiagnosisDetail($orderId, $companyId);
        $today = date('Y-m-d');

        // AI without repaso (semen S-B): the straws are the only exposure (IA11), and a female never
        // inseminated is not scanned (IA12).
        $strawsOnly = $order->isInsemination() && !$order->hadRepasoBulls();
        $lastInsemination = [];
        $notInseminatedReason = [];
        foreach ($order->getFemaleExposures() as $exposure) {
            $lastInsemination[(int) $exposure['female_caravan_id']] = $exposure['last_insemination_on'] ?? null;
            $notInseminatedReason[(int) $exposure['female_caravan_id']] = $exposure['not_inseminated_reason'] ?? null;
        }

        // Candidate sires per female; the sire is confirmed at the chute only with a sole bull (or
        // a sole semen sire without repaso on AI orders).
        $bullIdentification = [];
        $repasoStaysById = [];
        foreach ($order->getMaleDetails() as $male) {
            $bullId = (int) $male['male_caravan_id'];
            $bullIdentification[$bullId] = $male['identification'] ?? null;
            $repasoStaysById[$bullId] = [
                'id' => $bullId,
                'identification' => (string) ($male['identification'] ?? $bullId),
                'joined_at' => $male['joined_at'] ?? null,
                'retired_at' => $male['retired_at'] ?? null,
            ];
        }
        $aiInseminationsByFemale = $order->isInsemination()
            ? $this->inseminations->liveSiresByOrder($orderId, $companyId)
            : [];

        $females = array_map(static function (array $female) use ($order, $bullIdentification, $repasoStaysById, $aiInseminationsByFemale, $today, $strawsOnly, $lastInsemination, $notInseminatedReason): array {
            $id = (int) $female['female_caravan_id'];
            $candidatesByKey = [];
            $liveIns = $aiInseminationsByFemale[$id] ?? [];
            foreach ($liveIns as $ins) {
                if ($ins['caravan_id'] !== null) {
                    $key = "caravan:{$ins['caravan_id']}";
                    $candidatesByKey[$key] = [
                        'type' => 'caravan',
                        'id' => (int) $ins['caravan_id'],
                        'semen_sire_id' => null,
                        'identification' => (string) ($ins['caravan_identification'] ?? $ins['sire_name']),
                    ];
                } else {
                    $key = "sire:{$ins['semen_sire_id']}";
                    $candidatesByKey[$key] = [
                        'type' => 'semen_sire',
                        'id' => null,
                        'semen_sire_id' => (int) $ins['semen_sire_id'],
                        'identification' => (string) $ins['sire_name'],
                    ];
                }
            }
            $repasoForFemale = [];
            foreach ($order->getSireCandidateIdsFor($id) as $bullId) {
                $key = "caravan:{$bullId}";
                $candidatesByKey[$key] ??= [
                    'type' => 'caravan',
                    'id' => $bullId,
                    'semen_sire_id' => null,
                    'identification' => (string) ($bullIdentification[$bullId] ?? $bullId),
                ];
                if (isset($repasoStaysById[$bullId])) {
                    $repasoForFemale[] = $repasoStaysById[$bullId];
                }
            }
            $female['sire_candidates'] = array_values($candidatesByKey);

            $stage = $female['gestation_stage'] !== null ? GestationStage::tryFrom((string) $female['gestation_stage']) : null;
            $female['suggested_sire'] = ($order->isInsemination() && $female['reproductive_status'] === 'PREGNANT' && $female['diagnosed_at'] !== null)
                ? AiSireSuggestion::suggest((string) $female['diagnosed_at'], $female['gestation_months'], $stage, $liveIns, $repasoForFemale)
                : null;
            $last = $lastInsemination[$id] ?? null;
            $isEmpty = $female['reproductive_status'] === 'EMPTY';
            $female['last_insemination_on'] = $last;
            $female['not_inseminated_reason'] = $notInseminatedReason[$id] ?? null;
            $female['is_not_inseminated'] = $strawsOnly && $last === null;
            // The day from which an empty is final: her last insemination under AI without repaso (IA11).
            $female['empty_final_after'] = $strawsOnly ? $last : null;

            if ($strawsOnly) {
                $final = EmptyVerdictValidity::isFinalAfterInsemination($female['diagnosed_at'], $last);
                $female['is_provisional_empty'] = $isEmpty && !$final;
                $female['is_final_if_closed_today'] = $female['is_not_inseminated'] || ($isEmpty ? $final : $female['reproductive_status'] !== 'UNCHECKED');

                return self::withConfirmation($female, $isEmpty && $final, $last, ServiceOrderEntity::SUGGESTED_AI_DIAGNOSIS_DELAY_DAYS);
            }

            // Provisional: scanned empty while still exposed. Closing today would or would not
            // make it final depending on the day of the verdict.
            $female['is_provisional_empty'] = $isEmpty
                && !EmptyVerdictValidity::isFinal($female['diagnosed_at'], $female['exposed_until']);
            $female['is_final_if_closed_today'] = $isEmpty
                ? EmptyVerdictValidity::isFinal($female['diagnosed_at'], $female['exposed_until'], $today)
                : !in_array($female['reproductive_status'], ['UNCHECKED'], true);

            return self::withConfirmation($female, $isEmpty && !$female['is_provisional_empty'], $female['exposed_until'], ServiceOrderEntity::SUGGESTED_DIAGNOSIS_DELAY_DAYS);
        }, $detail['females']);

        $pendingIfClosedToday = $order->getDiagnosisSummary($today)->pendingCount();

        return [
            'order_id' => $orderId,
            'code' => $order->getCode(),
            'batch_id' => $order->getBatchId(),
            'batch_name' => $order->getServedBatchesLabel(),
            'batches' => $order->getServedBatches(),
            'status' => $order->getStatus()->value,
            'service_method' => $order->getServiceMethod()->value,
            'suggested_diagnosis_date' => $order->getSuggestedDiagnosisDate(),
            'sole_bull_id' => $order->getSoleBullId(),
            'summary' => $order->getDiagnosisSummary()->toArray(),
            'pending_if_closed_today' => $pendingIfClosedToday,
            // Cows rested after calving against cows that were not, at the tacto; null when all were.
            'postpartum_rest' => $this->postpartumRest->compare($order),
            // Why an AI client (assistant, MCP) cannot close it; null when it can.
            'ai_close_blocker' => $this->aiClosingPolicy->blocker($order, $pendingIfClosedToday),
            'rounds' => $detail['rounds'],
            'by_batch' => self::byBatch($females),
            'females' => $females,
            'incidents' => $this->incidentRepository->listByOrder($orderId),
        ];
    }

    /**
     * The tacto per batch the females were with the bulls in (P17): an order that served two
     * batches reports the pregnancy rate of each, not one blended figure. The rate is pregnant over
     * the females still counted (exited ones out); null while none is.
     *
     * @param list<array<string, mixed>> $females
     * @return list<array{batch_id: ?int, batch_name: ?string, females: int, pregnant: int, empty: int, unchecked: int, exited: int, pregnancy_rate: ?float}>
     */
    private static function byBatch(array $females): array
    {
        $groups = [];
        foreach ($females as $female) {
            $key = (string) ($female['exposed_batch_id'] ?? 'none');
            $groups[$key] ??= [
                'batch_id' => $female['exposed_batch_id'] ?? null,
                'batch_name' => $female['exposed_batch_name'] ?? null,
                'females' => 0, 'pregnant' => 0, 'empty' => 0, 'unchecked' => 0, 'exited' => 0,
            ];
            $groups[$key]['females']++;
            $status = (string) $female['reproductive_status'];
            match ($status) {
                'PREGNANT' => $groups[$key]['pregnant']++,
                'EMPTY' => $groups[$key]['empty']++,
                'EXITED' => $groups[$key]['exited']++,
                default => $groups[$key]['unchecked']++,
            };
        }

        return array_values(array_map(static function (array $group): array {
            $counted = $group['females'] - $group['exited'];
            $group['pregnancy_rate'] = $counted > 0 ? round(100 * $group['pregnant'] / $counted, 1) : null;

            return $group;
        }, $groups));
    }

    /**
     * When her empty can be trusted (her last day with the bull or straw + the detection delay),
     * and whether a final empty was scanned before it and is suggested for a re-check.
     *
     * @param array<string, mixed> $female
     * @return array<string, mixed>
     */
    private static function withConfirmation(array $female, bool $finalEmpty, ?string $lastServedOn, int $days): array
    {
        $confirmFrom = EmptyVerdictValidity::confirmFrom($lastServedOn, $days);
        $female['empty_confirm_from'] = $confirmFrom;
        $female['is_empty_to_confirm'] = $finalEmpty && EmptyVerdictValidity::isToConfirm($female['diagnosed_at'] ?? null, $confirmFrom);

        return $female;
    }
}
