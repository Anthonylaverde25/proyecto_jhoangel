<?php

declare(strict_types=1);

namespace App\Core\Entities;

/**
 * One breed of an entry order, with its coat colour when declared. Its position is printed as a
 * letter (1 → A) and is what a caravan of a multi-breed order refers to. It may belong to one
 * category line ("Angus Negro, the heifers"): a caravan of that line is of that breed, and one of
 * another line of this breed is reported. Null: a breed of the whole troop. A line with several
 * breeds may say how many head are of each ("3 Angus, 2 Hereford"); it is optional. A breed of a
 * category of both sexes (Ternero) may also say how many of those head are males and females
 * ("5 Angus: 2 machos y 3 hembras"); both or neither.
 */
final class EntryOrderBreedEntity
{
    public function __construct(
        private readonly ?int $id,
        private readonly int $position,
        private readonly int $breedId,
        private readonly ?int $colorId,
        private readonly ?string $breedName = null,
        private readonly ?string $colorName = null,
        private readonly ?int $categoryPosition = null,
        private readonly ?int $headCount = null,
        private readonly ?int $maleCount = null,
        private readonly ?int $femaleCount = null
    ) {
    }

    /** Males of this breed, when the purchase says it (only for a category of both sexes). */
    public function getMaleCount(): ?int
    {
        return $this->maleCount;
    }

    /** Females of this breed, when the purchase says it (only for a category of both sexes). */
    public function getFemaleCount(): ?int
    {
        return $this->femaleCount;
    }

    /** Whether the purchase says how many males and females of this breed it brings. */
    public function hasSexCounts(): bool
    {
        return $this->maleCount !== null || $this->femaleCount !== null;
    }

    /** How many head of its category line are of this breed; null when the purchase does not say it. */
    public function getHeadCount(): ?int
    {
        return $this->headCount;
    }

    public function getCategoryPosition(): ?int
    {
        return $this->categoryPosition;
    }

    /** Whether an animal of this category line may be of this breed. */
    public function appliesTo(?int $linePosition): bool
    {
        return $this->categoryPosition === null || $linePosition === null || $this->categoryPosition === $linePosition;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function getLetter(): string
    {
        return chr(64 + $this->position);
    }

    public function getBreedId(): int
    {
        return $this->breedId;
    }

    public function getColorId(): ?int
    {
        return $this->colorId;
    }

    public function getBreedName(): ?string
    {
        return $this->breedName;
    }

    public function getColorName(): ?string
    {
        return $this->colorName;
    }

    /**
     * "Braford Colorado", or the breed alone when no colour was declared.
     */
    public function getLabel(): string
    {
        return trim(($this->breedName ?? '') . ' ' . ($this->colorName ?? ''));
    }
}
