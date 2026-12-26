<?php

declare(strict_types=1);

namespace App\Application\UseCases\ServiceOrders;

use App\Application\DTOs\ServiceOrders\AiClosingDictationDTO;
use App\Application\DTOs\ServiceOrders\CloseServiceOrderByAiDTO;
use App\Application\Services\AiServiceOrderClosingPolicy;
use App\Application\Services\BreedingStepDictation;
use App\Application\Services\BreedingStepReview;
use App\Application\Services\ConceptionOriginReview;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\ServiceClosureBullAction;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Exceptions\BreedingStepException;
use App\Core\Exceptions\ServiceOrderDomainException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Services\CaravanTagMatcher;
use App\Core\ValueObjects\CaravanTagMatch;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * "Cerrá la orden" from an AI client, checked first and recorded on the yes.
 *
 * The vientres come by tag as the user said them (the number alone is a suggestion, confirmed
 * when recording with the full tag). The check names what is still missing instead of failing: a
 * pending vientre nobody named, the decision on the bulls still in. A bull leaving now goes back
 * to his origin batch unless the user names another. Pregnant ones that were with other bulls
 * before are asked about too: when they got pregnant is the user's word, never read from the months. When nothing is missing, the closing of the
 * screen runs inside a transaction (rolled back while checking) and its outcome is reported: the
 * final rate, the animals moved, a continuation or a transfer order, the empties still to confirm.
 *
 * @phpstan-type Female array{identification: string, id: int}
 */
final class CloseServiceOrderByDictationUseCase
{
    public const MISSING_PENDING = 'PENDING';
    public const MISSING_BULLS = 'BULLS';
    public const MISSING_BULL_DESTINATION = 'BULL_DESTINATION';
    public const MISSING_CONCEPTION = 'CONCEPTION';
    public const MISSING_BREEDING_STEP = 'BREEDING_STEP';

    public function __construct(
        private readonly IServiceOrderRepository $orders,
        private readonly IBatchRepository $batches,
        private readonly AiServiceOrderClosingPolicy $policy,
        private readonly CloseServiceOrderByAiUseCase $close,
        private readonly ConceptionOriginReview $conceptionOrigins,
        private readonly BreedingStepReview $breedingReview,
        private readonly BreedingStepDictation $breedingDictation,
    ) {
    }

    /**
     * @return array{answer: array<string, mixed>, result: ?array<string, mixed>}
     *
     * @throws ServiceOrderDomainException
     */
    public function __invoke(AiClosingDictationDTO $dto): array
    {
        $order = $this->orders->findById($dto->serviceOrderId, $dto->companyId)
            ?? throw ServiceOrderDomainException::domainError('La orden de servicio no existe.');

        $answer = [
            'dry_run' => $dto->dryRun,
            'closed' => false,
            'ready' => false,
            'order_id' => (int) $order->getId(),
            'code' => $order->getCode(),
            'batch_name' => $order->getServedBatchesLabel(),
            'closing_date' => $dto->closingDate,
        ];

        // A retried call: the order was closed that same day.
        if ($order->getStatus() === ServiceOrderStatus::SUCCESS && $order->getDiagnosisCompletedAt() === $dto->closingDate) {
            return ['answer' => ['closed' => true, 'already_closed' => true] + $answer, 'result' => null];
        }
        $blocker = $this->policy->statusBlocker($order);
        if ($blocker !== null) {
            throw ServiceOrderDomainException::domainError($blocker);
        }

        $females = $this->females($order, $dto->companyId);
        $byId = array_column($females, 'identification', 'id');
        [$emptyIds, $notDiagnosed, $resolved, $problems, $pregnantIds] = $this->resolveTags($dto, $females, $order->getCode());

        $summary = $order->getDiagnosisSummary($dto->closingDate);
        $named = array_merge($emptyIds, $pregnantIds, array_column($notDiagnosed, 'female_caravan_id'));
        $unnamed = array_values(array_diff($summary->getPendingFemaleIds(), $named));
        // "El resto …": the user said it of every pending vientre they did not name.
        if ($dto->restNotDiagnosedReason !== null && $problems === []) {
            foreach ($unnamed as $id) {
                $notDiagnosed[] = ['female_caravan_id' => $id, 'reason' => $dto->restNotDiagnosedReason, 'notes' => null];
                $resolved[] = ['said' => 'resto', 'identification' => $byId[$id] ?? (string) $id, 'as' => 'NOT_DIAGNOSED', 'reason' => $dto->restNotDiagnosedReason];
            }
            $unnamed = [];
        }

        $dayProblem = $order->closingDayProblem($dto->closingDate, $named);
        if ($dayProblem !== null) {
            $problems[] = ['said' => null, 'message' => $dayProblem];
        }

        $missing = [];
        if ($unnamed !== []) {
            $missing[] = self::MISSING_PENDING;
        }

        $questions = array_map(static fn (array $question): array => $question + [
            'answered' => array_filter($question['females'], static fn (array $f): bool => !isset($dto->conceptionOrigins[$f['caravan_id']])) === [],
        ], $this->conceptionOrigins->questions($order, [], $dto->closingDate));
        if (in_array(false, array_column($questions, 'answered'), true)) {
            $missing[] = self::MISSING_CONCEPTION;
        }

        // Pregnant ones in Recría batches: how each batch becomes Cría is asked, never chosen here.
        $breedingQuestions = $this->breedingReview->questionsForClosing(
            $order,
            array_fill_keys($pregnantIds, ['is_pregnant' => true]) + array_fill_keys($emptyIds, ['is_pregnant' => false])
        );
        $breeding = $this->breedingDictation->resolve($breedingQuestions, $dto->breedingSteps, $dto->dryRun);
        array_push($problems, ...$breeding['problems']);
        $breedingQuestions = $this->breedingDictation->pending($breedingQuestions, $breeding['steps']);
        if (array_filter(array_column($breedingQuestions, 'missing')) !== []) {
            $missing[] = self::MISSING_BREEDING_STEP;
        }

        $needsBulls = $this->policy->needsBullDecision($order);
        $bulls = $needsBulls ? $this->bullPlan($order, $dto) : [];
        $bullDestination = $dto->bullDestinationBatchId;
        if ($needsBulls && $dto->bullAction === null) {
            $missing[] = self::MISSING_BULLS;
        } elseif ($needsBulls && $dto->bullAction !== ServiceClosureBullAction::STAY && $bullDestination === null) {
            // No batch said: each bull goes back to his origin (a scheduled transfer needs one common batch).
            $origins = array_unique(array_column($bulls, 'destination_batch_id'));
            if (in_array(null, $origins, true) || ($dto->bullAction === ServiceClosureBullAction::SCHEDULE && count($origins) !== 1)) {
                $missing[] = self::MISSING_BULL_DESTINATION;
            } elseif ($dto->bullAction === ServiceClosureBullAction::SCHEDULE) {
                $bullDestination = (int) $origins[0];
            }
        }

        // Destinations are checked now too, so the user hears everything at once.
        foreach ([
            [$dto->emptiesTargetBatchId, 'las vacías'],
            [$dto->bullAction !== ServiceClosureBullAction::STAY ? $dto->bullDestinationBatchId : null, 'los toros'],
            [$dto->remainingFemalesTargetBatchId, 'los vientres no preñados'],
        ] as [$batchId, $who]) {
            try {
                $this->policy->assertDestination($batchId, $order, $who);
            } catch (ServiceOrderDomainException $e) {
                $problems[] = ['said' => null, 'message' => $e->getMessage()];
            }
        }

        $answer += [
            'resolved' => $resolved,
            'problems' => $problems,
            'missing' => $missing,
            'conception_questions' => $questions,
            'breeding_questions' => $breedingQuestions,
            'pending_unnamed' => array_map(static fn (int $id): string => $byId[$id] ?? (string) $id, $unnamed),
            'needs_bull_decision' => $needsBulls,
            'bulls' => $bulls,
            'non_pregnant_in_service_batch' => $needsBulls
                ? count($this->orders->findNonPregnantFemalesWithBulls((int) $order->getId()))
                : 0,
            'empties_to_confirm' => array_map(
                static fn (int $id): string => $byId[$id] ?? (string) $id,
                $summary->toArray()['empty_to_confirm_female_ids']
            ),
        ];
        if ($problems !== [] || $missing !== []) {
            return ['answer' => $answer, 'result' => null];
        }

        DB::beginTransaction();
        try {
            $result = ($this->close)(new CloseServiceOrderByAiDTO(
                serviceOrderId: (int) $order->getId(),
                companyId: $dto->companyId,
                userId: $dto->userId,
                closingDate: $dto->closingDate,
                observations: $dto->observations,
                notDiagnosed: $notDiagnosed,
                emptiesTargetBatchId: $dto->emptiesTargetBatchId,
                bullAction: $dto->bullAction,
                bullDestinationBatchId: $bullDestination,
                scheduledMovementDate: $dto->scheduledMovementDate,
                remainingFemalesAction: $dto->remainingFemalesAction,
                remainingFemalesTargetBatchId: $dto->remainingFemalesTargetBatchId,
                emptyFemaleIds: $emptyIds,
                pregnantFemaleIds: $pregnantIds,
                conceptionOrigins: $dto->conceptionOrigins,
                breedingSteps: $breeding['steps']
            ));
            $dto->dryRun ? DB::rollBack() : DB::commit();
        } catch (ServiceOrderDomainException $e) {
            DB::rollBack();
            if (!$dto->dryRun) {
                throw $e;
            }

            // A combination the closing refuses (e.g. empties that would stay with the bulls): said as it is.
            return ['answer' => ['refused' => $e->getMessage()] + $answer, 'result' => null];
        } catch (BreedingStepException $e) {
            DB::rollBack();
            // The answer needs one more thing (which batch, the name, the ones that stay…).
            $asked = $this->breedingDictation->pending($breedingQuestions, $breeding['steps'], $e);

            return ['answer' => ['missing' => [self::MISSING_BREEDING_STEP], 'breeding_questions' => $asked] + $answer, 'result' => null];
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        /** @var ServiceOrderEntity $closed */
        $closed = $result['order'];
        $after = $closed->getDiagnosisSummary()->toArray();

        return [
            'answer' => [
                'ready' => true,
                'closed' => !$dto->dryRun,
                'already_closed' => (bool) $result['already_closed'],
                'after' => [
                    // Over the females chosen for the service; the unplanned exposure is told apart.
                    'pregnant' => $after['rated_pregnant'],
                    'empty' => $after['rated_empty'],
                    'unplanned' => $after['unplanned'],
                    'not_diagnosed' => $after['not_diagnosed'],
                    'in_other_order' => $after['in_other_order'],
                    'exited' => $after['exited'],
                    'final_rate' => $closed->getFinalPregnancyRate() ?? $after['partial_rate'],
                ],
                'moved_female_count' => count($result['moved_female_ids']),
                'continuation_order' => $result['continuation_order']?->getCode(),
                'transfer_order' => $result['transfer_order']?->getCode(),
                'breeding_steps' => $result['breeding_steps'],
            ] + $answer,
            'result' => $dto->dryRun ? null : $result,
        ];
    }

    /** @return list<Female> */
    private function females(ServiceOrderEntity $order, int $companyId): array
    {
        return array_map(static fn (array $female): array => [
            'identification' => (string) $female['identification'],
            'id' => (int) $female['female_caravan_id'],
        ], $this->orders->getDiagnosisDetail((int) $order->getId(), $companyId)['females']);
    }

    /**
     * Each said tag to a vientre of the order; when recording, only full tags.
     *
     * @param list<Female> $females
     * @return array{0: list<int>, 1: list<array{female_caravan_id: int, reason: string, notes: ?string}>, 2: list<array<string, mixed>>, 3: list<array<string, mixed>>, 4: list<int>}
     */
    private function resolveTags(AiClosingDictationDTO $dto, array $females, string $code): array
    {
        $empty = [];
        $pregnant = [];
        $notDiagnosed = [];
        $resolved = [];
        $problems = [];
        $seen = [];

        $rows = array_merge(
            array_map(static fn (string $tag): array => ['tag' => $tag, 'as' => 'PREGNANT'], $dto->pregnantTags),
            array_map(static fn (string $tag): array => ['tag' => $tag, 'as' => 'EMPTY'], $dto->emptyTags),
            array_map(static fn (array $row): array => ['tag' => $row['tag'], 'as' => 'NOT_DIAGNOSED'] + $row, $dto->notDiagnosed)
        );
        foreach ($rows as $row) {
            $match = CaravanTagMatcher::match($row['tag'], $females);
            $problem = match (true) {
                $match->kind === CaravanTagMatch::AMBIGUOUS => "«{$row['tag']}» coincide con varios vientres: "
                    . implode(', ', array_column($match->options, 'identification')) . '. ¿Cuál es?',
                !$match->isFound() => "«{$row['tag']}» no es un vientre de la orden {$code}."
                    . ($match->options !== [] ? ' ¿Quisiste decir ' . implode(', ', array_column($match->options, 'identification')) . '?' : ''),
                $match->kind === CaravanTagMatch::NUMBER && !$dto->dryRun => "«{$row['tag']}» sería {$match->match['identification']}: confirmalo y mandá la caravana completa.",
                isset($seen[$match->match['id']]) => "{$match->match['identification']} aparece dos veces.",
                default => null,
            };
            if ($problem !== null) {
                $problems[] = ['said' => $row['tag'], 'message' => $problem];
                continue;
            }

            $id = (int) $match->match['id'];
            $seen[$id] = true;
            $resolved[] = ['said' => $row['tag'], 'identification' => $match->match['identification'], 'as' => $row['as'], 'reason' => $row['reason'] ?? null];
            if ($row['as'] === 'EMPTY') {
                $empty[] = $id;
            } elseif ($row['as'] === 'PREGNANT') {
                $pregnant[] = $id;
            } else {
                $notDiagnosed[] = ['female_caravan_id' => $id, 'reason' => $row['reason'], 'notes' => $row['notes'] ?? null];
            }
        }

        return [$empty, $notDiagnosed, $resolved, $problems, $pregnant];
    }

    /**
     * The bulls still in and where each would go: the batch said, else his origin (never guessed).
     *
     * @return list<array{identification: string, origin_batch_name: ?string, destination_batch_id: ?int, destination_batch_name: ?string, source: ?string}>
     */
    private function bullPlan(ServiceOrderEntity $order, AiClosingDictationDTO $dto): array
    {
        $active = $order->getActiveMaleCaravanIds();
        $origins = $this->orders->findBullOrigins((int) $order->getId(), $active, $dto->companyId);
        $plan = [];
        foreach ($order->getMaleDetails() as $male) {
            $id = (int) $male['male_caravan_id'];
            if (!in_array($id, $active, true)) {
                continue;
            }
            $origin = $origins[$id] ?? null;
            $originBatch = $origin !== null ? $this->batches->findById((int) $origin['batch_id']) : null;
            $usableOrigin = $originBatch !== null && $originBatch->isActive() && !$originBatch->isSystem() ? $originBatch : null;
            $said = $dto->bullDestinationBatchId !== null ? $this->batches->findById($dto->bullDestinationBatchId) : null;
            $target = $said ?? $usableOrigin;

            $plan[] = [
                'identification' => (string) ($male['identification'] ?? $id),
                'origin_batch_name' => $origin['batch_name'] ?? null,
                'destination_batch_id' => $target?->getId(),
                'destination_batch_name' => $target?->getName(),
                'source' => $said !== null ? 'SAID' : ($usableOrigin !== null ? 'ORIGIN' : null),
            ];
        }

        return $plan;
    }
}
