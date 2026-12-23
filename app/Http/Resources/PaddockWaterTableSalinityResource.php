<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\PaddockWaterTableSalinityEntity;
use App\Core\Enums\WaterTableSalinityLevel;

/** The salinity samples of the water table of a paddock, each with the range it falls in. */
final class PaddockWaterTableSalinityResource
{
    /** @return array<string, mixed> */
    public static function row(PaddockWaterTableSalinityEntity $sample): array
    {
        return [
            'id' => $sample->id,
            'paddock_id' => $sample->paddockId,
            'sampled_on' => $sample->sampledOn,
            'salinity_ds_m' => $sample->salinityDsM,
            'level' => $sample->level()->value,
            'level_label' => $sample->level()->label(),
            'notes' => $sample->notes,
        ];
    }

    /** The ranges and where they come from, so no screen keeps its own copy. @return array<string, mixed> */
    public static function reference(): array
    {
        return [
            'source' => WaterTableSalinityLevel::SOURCE,
            'levels' => array_map(static fn (WaterTableSalinityLevel $level): array => [
                'level' => $level->value,
                'label' => $level->label(),
                'range' => $level->range(),
            ], WaterTableSalinityLevel::cases()),
        ];
    }
}
