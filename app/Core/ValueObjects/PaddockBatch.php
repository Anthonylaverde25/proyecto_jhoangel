<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

/**
 * What the paddock rules need to know about a batch, read without its heavy aggregates.
 */
final readonly class PaddockBatch
{
    public const QUARANTINE = 'QUARANTINE';

    public function __construct(
        public int $id,
        public string $name,
        public ?string $typeCode,
        public bool $isActive,
        public bool $isSystem,
        public bool $isExternal,
        public ?bool $isConfined,
        public int $heads,
        public ?float $totalKg,
    ) {
    }

    public function isQuarantine(): bool
    {
        return $this->typeCode === self::QUARANTINE;
    }

    /** Own, live animals: system batches (deaths, exits, transit) never occupy a paddock, quarantine does. */
    public function canOccupyAPaddock(): bool
    {
        return !$this->isExternal && (!$this->isSystem || $this->isQuarantine());
    }
}
