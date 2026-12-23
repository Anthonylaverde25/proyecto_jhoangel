<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\PaddockWaterTableSalinityMapper;
use App\Core\Entities\PaddockWaterTableSalinityEntity;
use App\Core\Interfaces\IPaddockWaterTableSalinityRepository;
use App\Models\PaddockWaterTableSalinity;
use Illuminate\Database\Eloquent\Builder;

class EloquentPaddockWaterTableSalinityRepository implements IPaddockWaterTableSalinityRepository
{
    public function ofPaddock(int $paddockId, int $companyId): array
    {
        return $this->newestFirst($companyId)
            ->where('paddock_id', $paddockId)
            ->get()
            ->map(static fn (PaddockWaterTableSalinity $model): PaddockWaterTableSalinityEntity => PaddockWaterTableSalinityMapper::toEntity($model))
            ->all();
    }

    public function lastByPaddock(int $companyId): array
    {
        $byPaddock = [];
        foreach ($this->newestFirst($companyId)->get() as $model) {
            $byPaddock[(int) $model->paddock_id] ??= PaddockWaterTableSalinityMapper::toEntity($model);
        }

        return $byPaddock;
    }

    public function save(PaddockWaterTableSalinityEntity $sample): PaddockWaterTableSalinityEntity
    {
        $attributes = PaddockWaterTableSalinityMapper::toEditableAttributes($sample);
        if ($sample->id !== null) {
            $model = $this->rows($sample->companyId)->findOrFail($sample->id);
            $model->update($attributes);

            return PaddockWaterTableSalinityMapper::toEntity($model);
        }

        return PaddockWaterTableSalinityMapper::toEntity(PaddockWaterTableSalinity::withoutGlobalScopes()->create($attributes + [
            'company_id' => $sample->companyId,
            'paddock_id' => $sample->paddockId,
            'recorded_by_user_id' => $sample->recordedByUserId,
        ]));
    }

    public function delete(int $sampleId, int $companyId): void
    {
        $this->rows($companyId)->whereKey($sampleId)->delete();
    }

    private function newestFirst(int $companyId): Builder
    {
        return $this->rows($companyId)->orderByDesc('sampled_on')->orderByDesc('id');
    }

    private function rows(int $companyId): Builder
    {
        return PaddockWaterTableSalinity::withoutGlobalScopes()->where('company_id', $companyId);
    }
}
