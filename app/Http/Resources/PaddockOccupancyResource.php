<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\ValueObjects\PaddockCategoryWeight;
use App\Core\ValueObjects\PaddockOccupancy;
use App\Core\ValueObjects\PaddockOccupant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** A paddock today. @property-read PaddockOccupancy $resource */
class PaddockOccupancyResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $o = $this->resource;
        $since = $o->occupiedSince();
        $waterlogging = $o->currentWaterlogging();

        return [
            ...(new PaddockResource($o->paddock))->toArray($request),
            'is_occupied' => $o->isOccupied(),
            'occupied_since' => $since,
            'days_occupied' => PaddockDays::since($since),
            'last_left_on' => $o->isOccupied() ? null : $o->lastLeftOn,
            'days_resting' => $o->isOccupied() ? null : PaddockDays::since($o->lastLeftOn),
            'heads' => $o->heads(),
            'total_kg' => $o->totalKg(),
            'heads_per_ha' => $o->headsPerHa(),
            // The average is told per category: one figure over cows and calves describes no animal.
            'category_weights' => array_map(static fn (PaddockCategoryWeight $c) => [
                'category_id' => $c->categoryId,
                'name' => $c->name,
                ...self::weightFigures($c),
                // Ternero is told per sex as well, males first; null for a category of one sex.
                'sexes' => $c->sexes === [] ? null : array_map(
                    static fn (PaddockCategoryWeight $s) => ['sex' => $s->sex, ...self::weightFigures($s)],
                    $c->sexes,
                ),
            ], $o->categoryWeights),
            'batches' => array_map(fn (PaddockOccupant $occupant) => [
                'id' => $occupant->batch->id,
                'name' => $occupant->batch->name,
                'type_code' => $occupant->batch->typeCode,
                'heads' => $occupant->batch->heads,
                'total_kg' => $occupant->batch->totalKg,
                'since' => $occupant->enteredOn,
                'days' => PaddockDays::since($occupant->enteredOn),
                // Females today: the batches where the bulls can be let out (P12).
                'females' => $o->femaleHeads[$occupant->batch->id] ?? 0,
                // Its bulls serving in another paddock: still its own, counted where they are.
                'serving_away' => count(array_filter($o->bullsServingAway, static fn (array $b): bool => $b['batch_id'] === $occupant->batch->id)),
            ], $o->occupants),
            'service' => $o->service,
            // Who is physically here: heads above already count them where they are.
            'bulls_serving_here' => $o->bullsServingHere,
            'bulls_serving_away' => $o->bullsServingAway,
            // Forage, natural field, stubble or crop, with its plants; null when it was never recorded.
            'current_cover' => $o->cover === null ? null : (new PaddockCoverResource($o->cover))->toArray($request),
            // Upland, midslope, lowlands, with their hectares if known; empty when it was never declared.
            'environments' => PaddockEnvironmentResource::rows($o->environments, $request),
            // The water it has today; null when it has none.
            'waterlogging' => $waterlogging === null ? null : (new PaddockWaterloggingResource($waterlogging))->toArray($request),
            // The times it was under water and its low land; null when there is nothing to tell.
            'waterlogging_tendency' => PaddockWaterloggingResource::tendency($o->waterloggingTendency()),
            // Its last reading, with what it changed; null when it was never measured.
            'water_table' => PaddockWaterTableReadingResource::rows($o->lastWaterTableReadings)[0] ?? null,
            // Its last salinity sample, with a day of its own; null when it was never sampled.
            'water_table_salinity' => $o->lastWaterTableSalinity === null ? null : PaddockWaterTableSalinityResource::row($o->lastWaterTableSalinity),
        ];
    }

    /** @return array{heads: int, weighed: int, average_kg: ?float, total_kg: ?float} */
    private static function weightFigures(PaddockCategoryWeight $row): array
    {
        return [
            'heads' => $row->heads,
            'weighed' => $row->weighed,
            'average_kg' => $row->averageKg,
            'total_kg' => $row->totalKg,
        ];
    }
}
