<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Enums\ForageLifeCycle;

/**
 * A plant of a paddock's cover and when it was sown, if known. The name and life cycle come from the
 * company's list; they are read with the cover, never written with it.
 */
final readonly class CoverForage
{
    public function __construct(
        public int $forageId,
        public ?string $sownOn,
        public ?string $name = null,
        public ?ForageLifeCycle $lifeCycle = null,
    ) {
    }
}
