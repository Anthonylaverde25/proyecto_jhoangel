<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * The months declared at a tacto place the conception outside the days the female could conceive
 * in the order. A fact to settle, never a reason to reject the tacto.
 */
final readonly class ConceptionOutsideService
{
    public const BEFORE = 'BEFORE';
    public const AFTER = 'AFTER';

    public function __construct(
        /** BEFORE: earlier than her service started; AFTER: later than it ended. */
        public string $direction,
        public float $declaredMonths,
        public string $impliedConceptionDate,
        /** The service day it falls outside of: its start (BEFORE) or its end (AFTER). */
        public string $boundaryDate,
        public int $days
    ) {
    }

    public function isBefore(): bool
    {
        return $this->direction === self::BEFORE;
    }
}
