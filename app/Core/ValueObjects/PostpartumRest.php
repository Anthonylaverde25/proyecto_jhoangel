<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * A female that enters a service without the rest recommended after her last calving.
 *
 * FIT_DURING: she becomes fit while the service lasts (she enters, with fewer useful days).
 * NOT_FIT_IN_SERVICE: she is not fit before the service ends (she enters only if the user says so).
 */
final readonly class PostpartumRest
{
    public const FIT_DURING = 'FIT_DURING';
    public const NOT_FIT_IN_SERVICE = 'NOT_FIT_IN_SERVICE';

    public function __construct(
        public string $status,
        public string $lastCalving,
        public string $fitFrom,
        public int $daysSinceCalving,
        /** Days of service left once she is fit, both ends included; null when the service has no end. */
        public ?int $usefulDays
    ) {
    }

    public function reachesFitness(): bool
    {
        return $this->status === self::FIT_DURING;
    }
}
