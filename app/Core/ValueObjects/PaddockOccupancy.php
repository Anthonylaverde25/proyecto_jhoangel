<?php

declare(strict_types=1);

namespace App\Core\ValueObjects;

use App\Core\Entities\PaddockCoverEntity;
use App\Core\Entities\PaddockEntity;
use App\Core\Entities\PaddockWaterloggingEntity;
use App\Core\Entities\PaddockWaterTableReadingEntity;
use App\Core\Entities\PaddockWaterTableSalinityEntity;

/**
 * A paddock today: its batches, heads and kg, since when it is occupied, or since when it rests.
 * Load per hectare is reported only when the paddock has a surface: never estimated.
 *
 * Heads are who is physically here: the bulls serving in this paddock count here, and the bulls of a
 * batch here that serve elsewhere do not, though every bull keeps belonging to his batch (his
 * Torada). The kg leave the bulls in service out, as the batch's own figures do.
 */
final readonly class PaddockOccupancy
{
    /**
     * @param list<PaddockOccupant> $occupants
     * @param array{order_id: int, code: string, together?: list<array{order_id: int, code: string}>}|null $service the order whose bulls are here today, with the others sharing the paddock
     * @param array<int, int> $femaleHeads females per batch, by batch id: where the bulls can be let out
     * @param list<PaddockCategoryWeight> $categoryWeights the animals here by category, never one mixed average
     * @param list<array{caravan_id: int, tag: string, order_id: int, code: string, batch_id: ?int, batch_name: ?string, since: string}> $bullsServingHere bulls of a batch elsewhere that serve here
     * @param list<array{caravan_id: int, tag: string, order_id: int, code: string, batch_id: ?int, paddock_id: int, paddock_name: ?string}> $bullsServingAway bulls of a batch here that serve in another paddock
     * @param list<PaddockEnvironmentArea> $environments
     * @param list<PaddockWaterloggingEntity> $waterloggings
     * @param list<PaddockWaterTableReadingEntity> $lastWaterTableReadings
     */
    public function __construct(
        public PaddockEntity $paddock,
        public array $occupants,
        public ?string $lastLeftOn,
        public ?array $service = null,
        public array $femaleHeads = [],
        public array $categoryWeights = [],
        public array $bullsServingHere = [],
        public array $bullsServingAway = [],
        /** What it is used for today; null when nobody recorded it, and always in a pen. */
        public ?PaddockCoverEntity $cover = null,
        /** Its kinds of land, highest first; empty when nobody declared them, and always in a pen. */
        public array $environments = [],
        /** Every time it was under water, newest first; always empty in a pen. */
        public array $waterloggings = [],
        /** The last reading of its water table and the one before; empty when never measured, and always in a pen. */
        public array $lastWaterTableReadings = [],
        /** The last salinity sample of its water table; null when never sampled, and always in a pen. */
        public ?PaddockWaterTableSalinityEntity $lastWaterTableSalinity = null,
    ) {
    }

    /** The water it has today; null when it has none. */
    public function currentWaterlogging(): ?PaddockWaterloggingEntity
    {
        foreach ($this->waterloggings as $waterlogging) {
            if ($waterlogging->isOpen()) {
                return $waterlogging;
            }
        }

        return null;
    }

    public function waterloggingTendency(): ?PaddockWaterloggingTendency
    {
        return PaddockWaterloggingTendency::of($this->paddock, $this->waterloggings, $this->environments);
    }

    public function isOccupied(): bool
    {
        return $this->occupants !== [] || $this->bullsServingHere !== [];
    }

    public function heads(): int
    {
        return array_sum(array_map(fn (PaddockOccupant $o) => $o->batch->heads, $this->occupants))
            - count($this->bullsServingAway)
            + count($this->bullsServingHere);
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
        $dates = [
            ...array_map(fn (PaddockOccupant $o) => $o->enteredOn, $this->occupants),
            ...array_column($this->bullsServingHere, 'since'),
        ];

        return $dates === [] ? null : min($dates);
    }

    public function headsPerHa(): ?float
    {
        $area = $this->paddock->areaHa !== null ? (float) $this->paddock->areaHa : 0.0;

        return $area > 0 && $this->isOccupied() ? round($this->heads() / $area, 2) : null;
    }
}
