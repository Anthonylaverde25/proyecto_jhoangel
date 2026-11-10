<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * What is known of a male to judge whether he could sire a calf: his current category, the day he
 * was born (only for calves born on the farm) and the day he was castrated, when it was registered.
 */
final readonly class SireFacts
{
    public function __construct(
        public int $id,
        public string $identification,
        public ?string $categoryCode,
        public ?string $categoryName,
        public ?string $birthDate,
        public ?string $castratedOn
    ) {
    }
}
