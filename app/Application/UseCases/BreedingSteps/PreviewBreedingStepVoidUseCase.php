<?php

declare(strict_types=1);

namespace App\Application\UseCases\BreedingSteps;

use App\Core\Exceptions\BreedingStepException;
use App\Core\Interfaces\IBreedingStepRepository;

/** What undoing a step to Cría would put back, or why it cannot be undone. */
final class PreviewBreedingStepVoidUseCase
{
    public function __construct(
        private readonly IBreedingStepRepository $steps,
        private readonly BreedingStepVoidPlanner $planner,
    ) {
    }

    /**
     * @return array{id: int, can_void: bool, blockers: list<string>, effects: list<string>}
     *
     * @throws BreedingStepException the step does not exist
     */
    public function __invoke(int $stepId, int $companyId): array
    {
        $step = $this->steps->findById($stepId, $companyId) ?? throw new BreedingStepException('Ese paso a Cría no existe.');
        $plan = $this->planner->plan($step);

        return ['id' => $stepId, 'can_void' => !$plan->isBlocked(), 'blockers' => $plan->blockers, 'effects' => $plan->effects];
    }
}
