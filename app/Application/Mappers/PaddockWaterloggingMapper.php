<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\PaddockWaterloggingEntity;
use App\Core\Enums\WaterloggingExtent;
use App\Models\PaddockWaterlogging;

final class PaddockWaterloggingMapper
{
    public static function toEntity(PaddockWaterlogging $model): PaddockWaterloggingEntity
    {
        return new PaddockWaterloggingEntity(
            (int) $model->id,
            (int) $model->company_id,
            (int) $model->paddock_id,
            WaterloggingExtent::from((string) $model->extent),
            $model->started_on->format('Y-m-d'),
            $model->ended_on?->format('Y-m-d'),
            $model->area_ha !== null ? number_format((float) $model->area_ha, 2, '.', '') : null,
            $model->notes,
            $model->recorded_by_user_id,
        );
    }

    /** What a correction may change. @return array<string, mixed> */
    public static function toEditableAttributes(PaddockWaterloggingEntity $waterlogging): array
    {
        return [
            'extent' => $waterlogging->extent->value,
            'started_on' => $waterlogging->startedOn,
            'ended_on' => $waterlogging->endedOn,
            'area_ha' => $waterlogging->areaHa,
            'notes' => $waterlogging->notes,
        ];
    }
}
