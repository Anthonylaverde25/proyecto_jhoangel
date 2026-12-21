<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use InvalidArgumentException;

/**
 * From what share of a single breed a calf is proposed as that breed instead of Cruza, as the
 * company works it (D13). One for pure and synthetic breeds; it only applies to new calculations
 * (D14). Kept over 65536 like the breed shares.
 */
final readonly class BreedPurityThreshold
{
    /** 100 % */
    public const WHOLE = 65536;
    /** 96.88 % (31/32) */
    public const THIRTY_ONE_THIRTY_SECONDS = 63488;
    /** 93.75 % (15/16), the default */
    public const FIFTEEN_SIXTEENTHS = 61440;
    /** 87.5 % (7/8) */
    public const SEVEN_EIGHTHS = 57344;

    public const DEFAULT = self::FIFTEEN_SIXTEENTHS;

    /** @var list<int> */
    public const ALLOWED = [self::WHOLE, self::THIRTY_ONE_THIRTY_SECONDS, self::FIFTEEN_SIXTEENTHS, self::SEVEN_EIGHTHS];

    public function __construct(public int $share = self::DEFAULT)
    {
        if (!in_array($share, self::ALLOWED, true)) {
            throw new InvalidArgumentException("{$share} is not an allowed breed purity threshold.");
        }
    }

    public function isReachedBy(int $share): bool
    {
        return $share >= $this->share;
    }

    public function percent(): float
    {
        return BreedComposition::percent($this->share);
    }
}
