<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * One category of the animals in a paddock today, across its batches: heads, how many carry a
 * weight and their average. A paddock's average is only told per category: a cow's weight says
 * nothing true about a calf grazing beside her.
 */
final readonly class PaddockCategoryWeight
{
    public function __construct(
        public ?int $categoryId,
        public ?string $name,
        public int $heads,
        public int $weighed,
        public ?float $averageKg,
    ) {}
}
