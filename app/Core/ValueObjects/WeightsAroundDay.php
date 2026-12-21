<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/** What an animal's history says around the day of a weighing: the last one before, the one of that day and the last one after. */
final readonly class WeightsAroundDay
{
    public function __construct(
        public ?float $beforeKg = null,
        public ?string $beforeDate = null,
        public ?float $sameDayKg = null,
        public ?string $afterDate = null,
    ) {}
}
