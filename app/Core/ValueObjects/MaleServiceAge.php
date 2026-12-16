<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * From what age a male that is not castrated can serve, as the company defines it, and how many
 * months before he is warned about when he lives with females.
 */
final readonly class MaleServiceAge
{
    public const DEFAULT_MONTHS = 10;
    public const DEFAULT_WARNING_MONTHS = 1;
    public const MIN_MONTHS = 6;
    public const MAX_MONTHS = 18;
    public const MAX_WARNING_MONTHS = 3;

    public function __construct(
        public int $months = self::DEFAULT_MONTHS,
        public int $warningMonths = self::DEFAULT_WARNING_MONTHS,
    ) {
    }

    /**
     * The age used to judge who could have sired a calf. A company may prevent later than the
     * default, but that never discards a younger male who may be the real sire.
     */
    public function monthsForPaternity(): int
    {
        return min($this->months, self::DEFAULT_MONTHS);
    }
}
