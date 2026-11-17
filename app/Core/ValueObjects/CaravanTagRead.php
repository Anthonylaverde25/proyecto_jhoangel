<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * What the vision reader saw on an ear tag photo. A reading is never the animal: the assistant
 * still looks the number up and only an exact match is taken as that caravan.
 */
final class CaravanTagRead
{
    /**
     * @param list<string> $alternatives other plausible readings of an ambiguous character
     */
    public function __construct(
        public readonly bool $isEarTag,
        public readonly ?string $identification,
        public readonly array $alternatives = [],
        public readonly float $confidence = 0.0,
    ) {
    }

    public function isReadable(): bool
    {
        return $this->isEarTag && $this->identification !== null && $this->identification !== '';
    }
}
