<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\PaddockWaterTableReadingMapper;
use App\Core\Entities\PaddockWaterTableReadingEntity;
use App\Core\Interfaces\IPaddockWaterTableRepository;
use App\Models\PaddockWaterTableReading;
use Illuminate\Database\Eloquent\Builder;

class EloquentPaddockWaterTableRepository implements IPaddockWaterTableRepository
{
    public function ofPaddock(int $paddockId, int $companyId): array
    {
        return $this->newestFirst($companyId)
            ->where('paddock_id', $paddockId)
            ->get()
            ->map(static fn (PaddockWaterTableReading $model): PaddockWaterTableReadingEntity => PaddockWaterTableReadingMapper::toEntity($model))
            ->all();
    }

    public function lastTwoByPaddock(int $companyId): array
    {
        $byPaddock = [];
        foreach ($this->newestFirst($companyId)->get() as $model) {
            $paddockId = (int) $model->paddock_id;
            if (count($byPaddock[$paddockId] ?? []) < 2) {
                $byPaddock[$paddockId][] = PaddockWaterTableReadingMapper::toEntity($model);
            }
        }

        return $byPaddock;
    }

    public function save(PaddockWaterTableReadingEntity $reading): PaddockWaterTableReadingEntity
    {
        $attributes = PaddockWaterTableReadingMapper::toEditableAttributes($reading);
        if ($reading->id !== null) {
            $model = $this->rows($reading->companyId)->findOrFail($reading->id);
            $model->update($attributes);

            return PaddockWaterTableReadingMapper::toEntity($model);
        }

        return PaddockWaterTableReadingMapper::toEntity(PaddockWaterTableReading::withoutGlobalScopes()->create($attributes + [
            'company_id' => $reading->companyId,
            'paddock_id' => $reading->paddockId,
            'recorded_by_user_id' => $reading->recordedByUserId,
        ]));
    }

    public function delete(int $readingId, int $companyId): void
    {
        $this->rows($companyId)->whereKey($readingId)->delete();
    }

    private function newestFirst(int $companyId): Builder
    {
        return $this->rows($companyId)->orderByDesc('measured_on')->orderByDesc('id');
    }

    private function rows(int $companyId): Builder
    {
        return PaddockWaterTableReading::withoutGlobalScopes()->where('company_id', $companyId);
    }
}
