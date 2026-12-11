<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\WeighingOrderAnimalEntity;
use App\Core\Entities\WeighingOrderEntity;
use App\Core\Entities\WeighingOrderHistoryEntity;
use App\Core\Enums\BatchWeighingEntry;
use App\Core\Enums\ShrunkCondition;
use App\Core\Enums\TransferOrderKind;
use App\Core\Enums\TransferOrderStatus;
use App\Core\Enums\WeighingOrderMode;
use App\Core\Enums\WeighingTypeCode;
use App\Core\ValueObjects\BatchWeighingMeasure;
use App\Core\ValueObjects\CageGroupWeighing;
use App\Core\ValueObjects\CategoryAverageWeighing;
use App\Models\WeighingOrder;
use App\Models\WeighingOrderAnimal;
use App\Models\WeighingOrderCategoryAverage;
use App\Models\WeighingOrderGroup;
use App\Models\WeighingOrderHistory;

final class WeighingOrderMapper
{
    public static function toEntity(WeighingOrder $model): WeighingOrderEntity
    {
        return new WeighingOrderEntity(
            id: (int) $model->id,
            companyId: (int) $model->company_id,
            code: (string) $model->code,
            status: TransferOrderStatus::from((string) $model->status),
            kind: TransferOrderKind::from((string) $model->kind),
            mode: WeighingOrderMode::from((string) $model->mode),
            type: WeighingTypeCode::from((string) $model->weighingType->code),
            batchId: $model->batch_id,
            shrunkCondition: ShrunkCondition::from((string) $model->shrunk_condition),
            shrinkPct: $model->shrink_pct !== null ? (float) $model->shrink_pct : null,
            weighingDate: $model->weighing_date->format('Y-m-d'),
            weighingTime: $model->weighing_time !== null ? substr((string) $model->weighing_time, 0, 5) : null,
            plannedHeadCount: (int) $model->planned_head_count,
            requestedByUserId: $model->requested_by_user_id,
            emittedAt: $model->emitted_at,
            firstExecutedAt: $model->first_executed_at,
            closedAt: $model->closed_at,
            responsable: $model->responsable,
            observations: $model->observations,
            measure: self::measure($model),
            animals: $model->animals->map(static fn (WeighingOrderAnimal $a) => new WeighingOrderAnimalEntity(
                id: (int) $a->id,
                caravanId: (int) $a->caravan_id,
                sourceBatchId: $a->source_batch_id,
                status: (string) $a->status,
                caravanWeightId: $a->caravan_weight_id,
                weighedAt: $a->weighed_at,
                identification: $a->caravan?->identification,
            ))->all(),
            batchName: $model->batch?->name,
            createdAt: $model->created_at,
            employeeId: $model->employee_id,
            completedByEmployeeId: $model->completed_by_employee_id,
            notifiedEmployeeId: $model->notified_employee_id,
            notifiedAt: $model->notified_at,
            assigneeName: $model->relationLoaded('assignee') && $model->assignee !== null
                ? trim($model->assignee->first_name . ' ' . $model->assignee->last_name)
                : null,
            completedByEmployeeName: $model->relationLoaded('completedByEmployee') && $model->completedByEmployee !== null
                ? trim($model->completedByEmployee->first_name . ' ' . $model->completedByEmployee->last_name)
                : null,
            notifiedEmployeeName: $model->relationLoaded('notifiedEmployee') && $model->notifiedEmployee !== null
                ? trim($model->notifiedEmployee->first_name . ' ' . $model->notifiedEmployee->last_name)
                : null,
            history: $model->relationLoaded('histories')
                ? $model->histories->map(static fn (WeighingOrderHistory $h): WeighingOrderHistoryEntity => new WeighingOrderHistoryEntity(
                    id: (int) $h->id,
                    fromStatus: $h->from_status,
                    toStatus: (string) $h->to_status,
                    actionUserId: $h->user_id,
                    actionUserName: $h->relationLoaded('user') ? $h->user?->name : null,
                    notes: $h->notes,
                    metadata: is_array($h->action_metadata) ? $h->action_metadata : null,
                    createdAt: $h->created_at,
                ))->all()
                : [],
            paddockId: $model->paddock_id,
            paddockName: $model->paddock?->name,
        );
    }

    private static function measure(WeighingOrder $model): ?BatchWeighingMeasure
    {
        $averages = $model->categoryAverages->map(
            static fn (WeighingOrderCategoryAverage $a) => new CategoryAverageWeighing(
                $a->category_id,
                (int) $a->head_count,
                (float) $a->average_weight,
                $a->category?->name,
                $a->batch_id,
                $a->batch?->name,
                (bool) $a->weighed_together,
                $a->sex,
            )
        )->all();

        return match (BatchWeighingEntry::tryFrom((string) $model->batch_entry)) {
            BatchWeighingEntry::AVERAGE => BatchWeighingMeasure::fromAverage(
                (int) $model->declared_head_count,
                (float) $model->declared_average_weight
            ),
            BatchWeighingEntry::LOADS => BatchWeighingMeasure::fromLoads($model->groups->map(
                static fn (WeighingOrderGroup $g) => new CageGroupWeighing(
                    (int) $g->sequence,
                    (int) $g->head_count,
                    (float) $g->gross_weight,
                    (float) $g->tare_weight,
                    $g->category_id,
                    $g->category?->name,
                    $g->batch_id,
                    $g->batch?->name,
                    $g->sex,
                )
            )->all(), $averages),
            BatchWeighingEntry::BY_CATEGORY => BatchWeighingMeasure::fromCategoryAverages($averages),
            null => null,
        };
    }
}
