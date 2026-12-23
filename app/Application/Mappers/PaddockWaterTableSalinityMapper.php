<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\PaddockWaterTableSalinityEntity;
use App\Models\PaddockWaterTableSalinity;

final class PaddockWaterTableSalinityMapper
{
    public static function toEntity(PaddockWaterTableSalinity $model): PaddockWaterTableSalinityEntity
    {
        return new PaddockWaterTableSalinityEntity(
            (int) $model->id,
            (int) $model->company_id,
            (int) $model->paddock_id,
            $model->sampled_on->format('Y-m-d'),
            number_format((float) $model->salinity_ds_m, 2, '.', ''),
            $model->notes,
            $model->recorded_by_user_id,
        );
    }

    /** What a correction may change. @return array<string, mixed> */
    public static function toEditableAttributes(PaddockWaterTableSalinityEntity $sample): array
    {
        return [
            'sampled_on' => $sample->sampledOn,
            'salinity_ds_m' => $sample->salinityDsM,
            'notes' => $sample->notes,
        ];
    }
}
