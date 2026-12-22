<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\BatchEntity;
use App\Core\Interfaces\IBatchRepository;
use App\Models\Batch;
use App\Application\Mappers\BatchMapper;

class EloquentBatchRepository implements IBatchRepository
{
    private array $relations = [
        'farm.provider',
        'batchType',
        'activity',
        'activeServiceOrder',
        'unclosedServiceOrder',
        'currentStay.paddock',
    ];

    public function findAll(?string $batchType = null, ?string $scope = null, ?string $paddock = null): array
    {
        $query = Batch::with($this->relations)->withPendingIdentification()->withNursingCalves()->withBullsOnService()->withServiceableFemales()->withFemalesInService();

        // "none" = in no paddock; an id = in that paddock today.
        if ($paddock === 'none') {
            $query->whereDoesntHave('currentStay');
        } elseif ($paddock !== null && ctype_digit($paddock)) {
            $query->whereHas('currentStay', fn ($q) => $q->where('paddock_id', (int) $paddock));
        }
        
        // Every farm is a provider's (D21): own batches have no farm, external ones do.
        if ($scope === 'own') {
            $query->whereNull('farm_id');
        } elseif ($scope === 'external') {
            $query->whereNotNull('farm_id');
        }

        if ($batchType !== null) {
            $query->whereHas('batchType', function ($q) use ($batchType) {
                $q->where('code', $batchType);
            });
        }

        return $query->get()
            ->map(fn (Batch $model) => BatchMapper::toEntity($model))
            ->toArray();
    }


    public function findById(int $id): ?BatchEntity
    {
        $model = Batch::with($this->relations)->withPendingIdentification()->withNursingCalves()->withBullsOnService()->withServiceableFemales()->withFemalesInService()->find($id);
        return $model ? BatchMapper::toEntity($model) : null;
    }

    public function findByNameAndFarmId(string $name, int $farmId): ?BatchEntity
    {
        $model = Batch::with($this->relations)
            ->where('name', $name)
            ->where('farm_id', $farmId)
            ->first();
        return $model ? BatchMapper::toEntity($model) : null;
    }

    public function findActiveByName(string $name): ?BatchEntity
    {
        $model = Batch::with($this->relations)
            ->where('name', $name)
            ->where('is_active', true)
            ->first();
        return $model ? BatchMapper::toEntity($model) : null;
    }

    public function findAllActiveByName(string $name): array
    {
        return Batch::with($this->relations)
            ->where('name', $name)
            ->where('is_active', true)
            ->get()
            ->map(fn (Batch $model) => BatchMapper::toEntity($model))
            ->all();
    }

    public function findActiveNamesByCompanyId(int $companyId): array
    {
        return Batch::withoutGlobalScope('company')
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->where('is_system', false)
            ->orderBy('name')
            ->pluck('name')
            ->map(fn ($name): string => (string) $name)
            ->values()
            ->all();
    }

    public function findByFarmId(int $farmId, ?string $batchType = null): array
    {
        $query = Batch::with($this->relations)->withPendingIdentification()->withNursingCalves()->withBullsOnService()->withServiceableFemales()->withFemalesInService()->where('farm_id', $farmId);

        if ($batchType !== null) {
            $query->whereHas('batchType', function ($q) use ($batchType) {
                $q->where('code', $batchType);
            });
        }

        return $query->get()
            ->map(fn (Batch $model) => BatchMapper::toEntity($model))
            ->toArray();
    }

    public function save(BatchEntity $batch): BatchEntity
    {
        $model = $batch->getId() !== null ? Batch::find($batch->getId()) : null;
        $model = BatchMapper::toModel($batch, $model);
        $model->save();

        return BatchMapper::toEntity($model);
    }

    public function changeType(int $batchId, int $batchTypeId): void
    {
        Batch::whereKey($batchId)->update(['batch_type_id' => $batchTypeId]);
    }

    public function changeActivity(int $batchId, int $activityId, ?int $batchTypeId): void
    {
        Batch::whereKey($batchId)->update(['activity_id' => $activityId, 'batch_type_id' => $batchTypeId]);
    }

    public function delete(int $id): bool
    {
        return (bool) Batch::destroy($id);
    }

    public function addWeight(
        int $batchId,
        ?float $weight,
        string $type,
        \DateTimeInterface $date,
        ?int $activityId = null,
        ?float $totalWeight = null,
        ?int $caravansCount = null,
        ?int $weighedCount = null,
        ?\DateTimeInterface $weightsAsOf = null,
        ?\App\Core\Enums\WeighingTypeCode $weighingType = null,
        ?int $weighingOrderId = null
    ): void {
        \App\Models\BatchWeight::create([
            'batch_id' => $batchId,
            'activity_id' => $activityId,
            'weight' => $weight,
            'total_weight' => $totalWeight,
            'caravans_count' => $caravansCount,
            'weighed_count' => $weighedCount,
            'weights_as_of' => $weightsAsOf?->format('Y-m-d'),
            'type' => $type,
            'weighing_date' => $date->format('Y-m-d'),
            'weighing_type_id' => $weighingType !== null
                ? \App\Models\WeighingType::where('code', $weighingType->value)->value('id')
                : null,
            'weighing_order_id' => $weighingOrderId,
        ]);

        // Sync the derived snapshot on the batch. A null average is propagated as null:
        // an emptied batch has no average, and a zero there would be a fabricated fact.
        $snapshot = ['current_weight' => $weight];

        if ($totalWeight !== null) {
            $snapshot['total_weight'] = $totalWeight;
        }

        if ($caravansCount !== null) {
            $snapshot['caravans_count'] = $caravansCount;
        }

        if ($weighedCount !== null) {
            $snapshot['weighed_count'] = $weighedCount;
        }

        \App\Models\Batch::where('id', $batchId)->update($snapshot);
    }

    public function findLatestWeight(int $batchId): ?\App\Core\Entities\BatchWeightEntity
    {
        $model = \App\Models\BatchWeight::with('activity')
            ->where('batch_id', $batchId)
            ->orderBy('weighing_date', 'desc')
            ->orderBy('id', 'desc')
            ->first();

        return $model !== null ? \App\Application\Mappers\BatchWeightMapper::toEntity($model) : null;
    }

    public function getWeights(int $batchId): array
    {
        return \App\Models\BatchWeight::with('activity')
            ->where('batch_id', $batchId)
            ->orderBy('weighing_date', 'asc')
            // The closing snapshot and the movement share a date: insertion order is
            // what keeps the step from being drawn upside down.
            ->orderBy('id', 'asc')
            ->get()
            ->map(fn (\App\Models\BatchWeight $model) => \App\Application\Mappers\BatchWeightMapper::toEntity($model))
            ->toArray();
    }

    public function findWeightAsOf(int $batchId, \DateTimeInterface $date): ?\App\Core\Entities\BatchWeightEntity
    {
        $model = \App\Models\BatchWeight::with('activity')
            ->where('batch_id', $batchId)
            ->where('weighing_date', '<=', $date->format('Y-m-d'))
            ->orderBy('weighing_date', 'desc')
            ->orderBy('id', 'desc')
            ->first();

        return $model !== null ? \App\Application\Mappers\BatchWeightMapper::toEntity($model) : null;
    }

    public function insertPastWeight(
        int $batchId,
        ?float $weight,
        string $type,
        \DateTimeInterface $date,
        ?int $activityId,
        float $totalWeight,
        int $caravansCount,
        int $weighedCount,
        ?\DateTimeInterface $weightsAsOf
    ): void {
        \App\Models\BatchWeight::create([
            'batch_id' => $batchId,
            'activity_id' => $activityId,
            'weight' => $weight,
            'total_weight' => $totalWeight,
            'caravans_count' => $caravansCount,
            'weighed_count' => $weighedCount,
            'weights_as_of' => $weightsAsOf?->format('Y-m-d'),
            'type' => $type,
            'weighing_date' => $date->format('Y-m-d'),
        ]);
    }

    public function shiftWeightsAfter(int $batchId, \DateTimeInterface $date, int $heads, int $weighed, float $totalWeight): void
    {
        $points = \App\Models\BatchWeight::where('batch_id', $batchId)
            ->where('weighing_date', '>', $date->format('Y-m-d'))
            ->get();

        foreach ($points as $point) {
            $weighedCount = (int) $point->weighed_count + $weighed;
            $total = (float) ($point->total_weight ?? 0.0) + $totalWeight;

            $point->caravans_count = (int) $point->caravans_count + $heads;
            $point->weighed_count = $weighedCount;
            $point->total_weight = $total;
            // The average of an empty set stays undefined, never zero.
            $point->weight = $weighedCount > 0 ? round($total / $weighedCount, 2) : null;
            $point->save();
        }
    }

    public function findSystemBatchByType(string $typeCode): ?BatchEntity
    {
        $model = Batch::with(['farm.provider', 'batchType', 'activity'])
            ->where('is_system', true)
            ->whereHas('batchType', function ($q) use ($typeCode) {
                $q->where('code', $typeCode);
            })
            ->first();

        return $model ? BatchMapper::toEntity($model) : null;
    }
}

