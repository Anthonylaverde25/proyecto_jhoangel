<?php

declare(strict_types=1);

namespace App\Application\UseCases\BreedingSteps;

use App\Application\Services\CaravanBatchMover;
use App\Application\Services\CaravanRecategorizer;
use App\Core\Entities\CaravanEntity;
use App\Core\Enums\CategoryChangeCause;
use App\Core\Enums\CategoryChangeSource;
use App\Core\Enums\TransferVoidMovement;
use App\Core\Exceptions\BreedingStepException;
use App\Core\Interfaces\IBatchRepository;
use App\Core\Interfaces\IBreedingStepRepository;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\Interfaces\ITransferOrderRepository;
use Illuminate\Support\Facades\DB;

/**
 * «Deshacer paso a Cría»: the animals go back to their Recría batch as if they had not passed, or
 * the batch that passed as a whole goes back to Recría. The tacto and its order are not touched;
 * the notice of pregnant females in Recría comes back, so it is decided again.
 */
final class VoidBreedingStepUseCase
{
    public function __construct(
        private readonly IBreedingStepRepository $steps,
        private readonly BreedingStepVoidPlanner $planner,
        private readonly IBatchRepository $batches,
        private readonly IPaddockRepository $paddocks,
        private readonly ITransferOrderRepository $transfers,
        private readonly IServiceOrderRepository $serviceOrders,
        private readonly CaravanBatchMover $mover,
        private readonly CaravanRecategorizer $recategorizer,
    ) {
    }

    /**
     * @return array{id: int, message: string, source_batch_id: int, target_batch_id: int}
     *
     * @throws BreedingStepException unknown, already undone, without a reason, or one that calved or left
     */
    public function __invoke(int $stepId, string $reason, int $companyId, ?int $userId): array
    {
        return DB::transaction(function () use ($stepId, $reason, $companyId, $userId): array {
            $step = $this->steps->findById($stepId, $companyId) ?? throw new BreedingStepException('Ese paso a Cría no existe.');
            $plan = $this->planner->plan($step);
            if ($plan->isBlocked()) {
                throw new BreedingStepException(implode(' ', $plan->blockers));
            }
            $step->void($reason, $userId, now()->toDateTimeString());

            $kind = $step->getKind();
            $note = "Se deshizo el paso a Cría: {$step->getVoidReason()}";
            // First what they are: the batch they go back to weighs and counts them by it.
            foreach ($plan->categories as $caravanId => $category) {
                $this->recategorizer->reclassify(
                    $this->caravan($plan, $caravanId),
                    $category['category_id'],
                    $category['subcategory_id'],
                    CategoryChangeCause::CORRECTION,
                    $step->getSteppedOn(),
                    CategoryChangeSource::MANUAL,
                    null,
                    $userId,
                    $note
                );
            }

            $kind->movesAnimals()
                ? $this->bringBack($plan, $note, $userId)
                : $this->batches->changeActivity($step->getSourceBatchId(), $step->getFromActivityId(), $step->getFromBatchTypeId());

            $this->steps->markVoided($step);
            if ($step->getServiceOrderId() !== null) {
                $this->serviceOrders->addHistoryNote($step->getServiceOrderId(), $companyId, $userId, "{$note}. " . implode(' ', $plan->effects));
            }

            return [
                'id' => $stepId,
                'message' => $kind->movesAnimals()
                    ? "Se deshizo el paso a Cría: volvieron a {$plan->source?->getName()}."
                    : "Se deshizo el paso a Cría: {$plan->source?->getName()} volvió a Recría.",
                'source_batch_id' => $step->getSourceBatchId(),
                'target_batch_id' => $step->getTargetBatchId(),
            ];
        });
    }

    private function bringBack(BreedingStepVoidPlan $plan, string $note, ?int $userId): void
    {
        $step = $plan->step;
        $source = $plan->source ?? throw new BreedingStepException('Ya no existe el lote del que salieron.');
        if (!$source->isActive()) {
            $source->activate();
            $source = $this->batches->save($source);
        }

        $ids = array_keys($plan->caravans);
        $this->steps->undoExposures($ids, $step->getSourceBatchId(), $step->getTargetBatchId(), $step->getSteppedOn());
        $this->mover->move($plan->caravans, $source, new \DateTime($step->getSteppedOn()), TransferVoidMovement::TYPE, $note, $userId);
        if ($plan->stayToReopen !== null) {
            $this->paddocks->reopenStay($plan->stayToReopen, $step->getCompanyId());
        }

        $order = $step->getTransferOrderId() !== null ? $this->transfers->findById($step->getTransferOrderId(), $step->getCompanyId()) : null;
        if ($order !== null) {
            $order->voidExecuted((string) $step->getVoidReason());
            $this->transfers->save($order, $userId, $step->getVoidReason(), ['action' => 'void_breeding_step', 'breeding_step_id' => $step->getId()]);
        }

        if ($plan->closesTarget && $plan->target !== null) {
            $plan->target->deactivate();
            $this->batches->save($plan->target);
        }
    }

    private function caravan(BreedingStepVoidPlan $plan, int $caravanId): CaravanEntity
    {
        return $plan->caravans[$caravanId] ?? throw new BreedingStepException("No se encuentra el animal {$caravanId}.");
    }
}
