<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\DestinationSexScope;

/**
 * One destination rule of an entry order: the own batch the animals of a category line go to —
 * all of them, only one sex, only one breed of the line, or one breed and sex. A received caravan
 * is created there directly.
 */
final class EntryOrderDestinationEntity
{
    public function __construct(
        private readonly int $categoryPosition,
        private readonly DestinationSexScope $sexScope,
        private readonly int $batchId,
        private readonly ?string $batchName = null,
        /** The breed line (A, B, C… by position) it takes; null for every breed of the line. */
        private readonly ?int $breedPosition = null
    ) {
    }

    public function getCategoryPosition(): int
    {
        return $this->categoryPosition;
    }

    public function getBreedPosition(): ?int
    {
        return $this->breedPosition;
    }

    public function getSexScope(): DestinationSexScope
    {
        return $this->sexScope;
    }

    public function getBatchId(): int
    {
        return $this->batchId;
    }

    public function getBatchName(): ?string
    {
        return $this->batchName;
    }

    public function withScope(DestinationSexScope $scope): self
    {
        return new self($this->categoryPosition, $scope, $this->batchId, $this->batchName, $this->breedPosition);
    }
}
