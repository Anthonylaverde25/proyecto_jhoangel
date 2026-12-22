<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\BreedingStepEntity;
use App\Core\Enums\BreedingStepKind;
use App\Core\ValueObjects\BreedingStepAnimal as StepAnimal;
use App\Models\BreedingStep;
use App\Models\BreedingStepAnimal;

final class BreedingStepMapper
{
    public static function toEntity(BreedingStep $model): BreedingStepEntity
    {
        return new BreedingStepEntity(
            id: (int) $model->id,
            companyId: (int) $model->company_id,
            kind: BreedingStepKind::from((string) $model->kind),
            sourceBatchId: (int) $model->source_batch_id,
            targetBatchId: (int) $model->target_batch_id,
            steppedOn: $model->stepped_on->format('Y-m-d'),
            fromActivityId: (int) $model->from_activity_id,
            toActivityId: (int) $model->to_activity_id,
            animals: $model->animals->map(static fn (BreedingStepAnimal $row): StepAnimal => new StepAnimal(
                caravanId: (int) $row->caravan_id,
                wasPregnant: (bool) $row->was_pregnant,
                movementId: $row->caravan_movement_id,
                becameReplacement: (bool) $row->became_replacement,
                fromCategoryId: $row->from_category_id,
                fromSubcategoryId: $row->from_subcategory_id,
            ))->values()->all(),
            fromBatchTypeId: $model->from_batch_type_id,
            lastMovementId: $model->last_movement_id,
            serviceOrderId: $model->service_order_id,
            transferOrderId: $model->transfer_order_id,
            recordedByUserId: $model->recorded_by_user_id,
            voidedAt: $model->voided_at?->format('Y-m-d H:i:s'),
            voidedByUserId: $model->voided_by_user_id,
            voidReason: $model->void_reason,
        );
    }

    /** @return array<string, mixed> */
    public static function toAttributes(BreedingStepEntity $step): array
    {
        return [
            'company_id' => $step->getCompanyId(),
            'kind' => $step->getKind()->value,
            'source_batch_id' => $step->getSourceBatchId(),
            'target_batch_id' => $step->getTargetBatchId(),
            'stepped_on' => $step->getSteppedOn(),
            'from_activity_id' => $step->getFromActivityId(),
            'to_activity_id' => $step->getToActivityId(),
            'from_batch_type_id' => $step->getFromBatchTypeId(),
            'last_movement_id' => $step->getLastMovementId(),
            'service_order_id' => $step->getServiceOrderId(),
            'transfer_order_id' => $step->getTransferOrderId(),
            'recorded_by_user_id' => $step->getRecordedByUserId(),
        ];
    }

    /** @return array<string, mixed> */
    public static function animalAttributes(StepAnimal $animal, int $companyId): array
    {
        return [
            'company_id' => $companyId,
            'caravan_id' => $animal->caravanId,
            'was_pregnant' => $animal->wasPregnant,
            'caravan_movement_id' => $animal->movementId,
            'became_replacement' => $animal->becameReplacement,
            'from_category_id' => $animal->fromCategoryId,
            'from_subcategory_id' => $animal->fromSubcategoryId,
        ];
    }
}
