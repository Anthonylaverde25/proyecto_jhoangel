<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\PaddockWaterloggingMapper;
use App\Core\Entities\PaddockWaterloggingEntity;
use App\Core\Interfaces\IPaddockWaterloggingRepository;
use App\Models\PaddockWaterlogging;
use Illuminate\Database\Eloquent\Builder;

class EloquentPaddockWaterloggingRepository implements IPaddockWaterloggingRepository
{
    public function ofPaddock(int $paddockId, int $companyId): array
    {
        return $this->newestFirst($companyId)
            ->where('paddock_id', $paddockId)
            ->get()
            ->map(static fn (PaddockWaterlogging $model): PaddockWaterloggingEntity => PaddockWaterloggingMapper::toEntity($model))
            ->all();
    }

    public function byPaddock(int $companyId): array
    {
        $byPaddock = [];
        foreach ($this->newestFirst($companyId)->get() as $model) {
            $byPaddock[(int) $model->paddock_id][] = PaddockWaterloggingMapper::toEntity($model);
        }

        return $byPaddock;
    }

    public function save(PaddockWaterloggingEntity $waterlogging): PaddockWaterloggingEntity
    {
        $attributes = PaddockWaterloggingMapper::toEditableAttributes($waterlogging);
        if ($waterlogging->id !== null) {
            $model = $this->rows($waterlogging->companyId)->findOrFail($waterlogging->id);
            $model->update($attributes);

            return PaddockWaterloggingMapper::toEntity($model);
        }

        return PaddockWaterloggingMapper::toEntity(PaddockWaterlogging::withoutGlobalScopes()->create($attributes + [
            'company_id' => $waterlogging->companyId,
            'paddock_id' => $waterlogging->paddockId,
            'recorded_by_user_id' => $waterlogging->recordedByUserId,
        ]));
    }

    public function delete(int $waterloggingId, int $companyId): void
    {
        $this->rows($companyId)->whereKey($waterloggingId)->delete();
    }

    private function newestFirst(int $companyId): Builder
    {
        return $this->rows($companyId)->orderByDesc('started_on')->orderByDesc('id');
    }

    private function rows(int $companyId): Builder
    {
        return PaddockWaterlogging::withoutGlobalScopes()->where('company_id', $companyId);
    }
}
