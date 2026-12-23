<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\PaddockWaterTableReadingEntity;
use App\Models\PaddockWaterTableReading;

final class PaddockWaterTableReadingMapper
{
    public static function toEntity(PaddockWaterTableReading $model): PaddockWaterTableReadingEntity
    {
        return new PaddockWaterTableReadingEntity(
            (int) $model->id,
            (int) $model->company_id,
            (int) $model->paddock_id,
            $model->measured_on->format('Y-m-d'),
            number_format((float) $model->depth_m, 2, '.', ''),
            $model->notes,
            $model->recorded_by_user_id,
        );
    }

    /** What a correction may change. @return array<string, mixed> */
    public static function toEditableAttributes(PaddockWaterTableReadingEntity $reading): array
    {
        return [
            'measured_on' => $reading->measuredOn,
            'depth_m' => $reading->depthM,
            'notes' => $reading->notes,
        ];
    }
}
