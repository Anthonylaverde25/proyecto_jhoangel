<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Entities\PaddockEntity;

/**
 * A paddock today: its batches, heads and kg, since when it is occupied, or since when it rests.
 * Load per hectare is reported only when the paddock has a surface: never estimated.
 */
final readonly class PaddockOccupancy
{
    /**
     * @param list<PaddockOccupant> $occupants
     * @param array{order_id: int, code: string, together?: list<array{order_id: int, code: string}>}|null $service the order whose bulls are here today, with the others sharing the paddock
     * @param array<int, int> $femaleHeads females per batch, by batch id: where the bulls can be let out
     * @param list<PaddockCategoryWeight> $categoryWeights the animals here by category, never one mixed average
     */
    public function __construct(
        public PaddockEntity $paddock,
        public array $occupants,
        public ?string $lastLeftOn,
        public ?array $service = null,
        public array $femaleHeads = [],
        public array $categoryWeights = [],
    ) {
    }

    public function isOccupied(): bool
    {
        return $this->occupants !== [];
    }

    public function heads(): int
    {
        return array_sum(array_map(fn (PaddockOccupant $o) => $o->batch->heads, $this->occupants));
    }

    /** Sum of the batches' recorded kg; null when no batch has a weight. */
    public function totalKg(): ?float
    {
        $known = array_filter(array_map(fn (PaddockOccupant $o) => $o->batch->totalKg, $this->occupants), fn ($kg) => $kg !== null);

        return $known === [] ? null : (float) array_sum($known);
    }

    /** The day the first batch still inside entered. */
    public function occupiedSince(): ?string
    {
        $dates = array_map(fn (PaddockOccupant $o) => $o->enteredOn, $this->occupants);

        return $dates === [] ? null : min($dates);
    }

    public function headsPerHa(): ?float
    {
        $area = $this->paddock->areaHa !== null ? (float) $this->paddock->areaHa : 0.0;

        return $area > 0 && $this->isOccupied() ? round($this->heads() / $area, 2) : null;
    }
}
