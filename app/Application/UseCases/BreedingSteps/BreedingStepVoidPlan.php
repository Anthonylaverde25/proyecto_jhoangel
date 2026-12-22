<?php

declare(strict_types=1);

namespace App\Application\UseCases\BreedingSteps;

use App\Core\Entities\BatchEntity;
use App\Core\Entities\BreedingStepEntity;
use App\Core\Entities\CaravanEntity;

/** What undoing a step to Cría does, or why it cannot be undone. */
final readonly class BreedingStepVoidPlan
{
    /**
     * @param list<string> $blockers
     * @param list<string> $effects
     * @param array<int, CaravanEntity> $caravans the ones of the step, by id
     * @param array<int, array{category_id: int, subcategory_id: ?int}> $categories what each one goes back to
     */
    public function __construct(
        public BreedingStepEntity $step,
        public ?BatchEntity $source,
        public ?BatchEntity $target,
        public array $blockers,
        public array $effects = [],
        public array $caravans = [],
        public array $categories = [],
        public bool $closesTarget = false,
        public ?int $stayToReopen = null,
    ) {
    }

    public function isBlocked(): bool
    {
        return $this->blockers !== [];
    }
}
