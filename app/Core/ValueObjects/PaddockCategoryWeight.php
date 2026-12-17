<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * One category of the animals in a paddock today, across its batches: heads, how many carry a
 * weight and their average. A paddock's average is only told per category: a cow's weight says
 * nothing true about a calf grazing beside her.
 *
 * Told per batch as well, for a paddock weighing: the batch is null when it spans the paddock. There
 * a category of both sexes (Ternero) comes one row per sex, since each sex gets its own average.
 * Across the paddock it comes as one row with its sexes inside, males first.
 */
final readonly class PaddockCategoryWeight
{
    /** @param list<PaddockCategoryWeight> $sexes a category of both sexes, told per sex; empty for the others */
    public function __construct(
        public ?int $categoryId,
        public ?string $name,
        public int $heads,
        public int $weighed,
        public ?float $averageKg,
        public ?int $batchId = null,
        public ?string $batchName = null,
        public ?string $sex = null,
        /** The kilos of the animals with a weight: those without one add nothing. */
        public ?float $totalKg = null,
        public array $sexes = [],
    ) {}
}
