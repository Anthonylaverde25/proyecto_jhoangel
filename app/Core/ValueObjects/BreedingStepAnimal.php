<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * An animal that became Cría with a step. The previous category is kept only when the step made her
 * replacement, so undoing it knows what she goes back to.
 */
final readonly class BreedingStepAnimal
{
    public function __construct(
        public int $caravanId,
        public bool $wasPregnant,
        // Null when the whole batch passed: nobody moved.
        public ?int $movementId = null,
        public bool $becameReplacement = false,
        public ?int $fromCategoryId = null,
        public ?int $fromSubcategoryId = null,
    ) {
    }
}
