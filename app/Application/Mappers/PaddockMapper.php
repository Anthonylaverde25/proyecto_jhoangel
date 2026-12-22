<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Entities\PaddockEntity;
use App\Core\Enums\PaddockKind;
use App\Core\Enums\PaddockStayExitSource;
use App\Core\Enums\PaddockStaySource;
use App\Models\BatchPaddockStay;
use App\Models\Paddock;

final class PaddockMapper
{
    public static function toEntity(Paddock $model): PaddockEntity
    {
        return new PaddockEntity(
            id: (int) $model->id,
            companyId: (int) $model->company_id,
            name: (string) $model->name,
            code: $model->code !== null ? (string) $model->code : null,
            areaHa: $model->area_ha !== null ? number_format((float) $model->area_ha, 2, '.', '') : null,
            kind: PaddockKind::from((string) $model->kind),
            isActive: (bool) $model->is_active,
            notes: $model->notes !== null ? (string) $model->notes : null,
            // Only present when the query joined the current outline (EloquentPaddockRepository).
            measuredAreaHa: $model->getAttribute('measured_area_ha') !== null
                ? number_format((float) $model->getAttribute('measured_area_ha'), 4, '.', '')
                : null,
            restTargetDays: $model->rest_target_days !== null ? (int) $model->rest_target_days : null,
        );
    }

    /** @return array<string, mixed> */
    public static function toAttributes(PaddockEntity $paddock): array
    {
        return [
            'company_id' => $paddock->companyId,
            'name' => $paddock->name,
            'code' => $paddock->code,
            'area_ha' => $paddock->areaHa,
            'rest_target_days' => $paddock->restTargetDays,
            'kind' => $paddock->kind->value,
            'is_active' => $paddock->isActive,
            'notes' => $paddock->notes,
        ];
    }

    public static function stayToEntity(BatchPaddockStay $model): BatchPaddockStayEntity
    {
        return new BatchPaddockStayEntity(
            id: (int) $model->id,
            companyId: (int) $model->company_id,
            batchId: (int) $model->batch_id,
            paddockId: (int) $model->paddock_id,
            enteredOn: self::date($model->entered_on),
            leftOn: $model->left_on !== null ? self::date($model->left_on) : null,
            source: PaddockStaySource::from((string) $model->source),
            exitSource: $model->exit_source !== null ? PaddockStayExitSource::from((string) $model->exit_source) : null,
            movedByUserId: $model->moved_by_user_id !== null ? (int) $model->moved_by_user_id : null,
            paddockName: $model->relationLoaded('paddock') ? $model->paddock?->name : null,
            batchName: $model->relationLoaded('batch') ? $model->batch?->name : null,
            // The paddock the batch went to when it left by a move (set by the paddock's history query).
            wentToPaddockName: isset($model->went_to_paddock_name) ? (string) $model->went_to_paddock_name : null,
        );
    }

    private static function date(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }
}
