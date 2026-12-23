<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\ForageMapper;
use App\Core\Entities\ForageEntity;
use App\Core\Interfaces\IForageRepository;
use App\Models\Forage;
use Illuminate\Database\Eloquent\Builder;

class EloquentForageRepository implements IForageRepository
{
    public function findById(int $id, int $companyId): ?ForageEntity
    {
        $model = $this->forages($companyId)->find($id);

        return $model ? ForageMapper::toEntity($model) : null;
    }

    public function findAll(int $companyId, bool $onlyActive = false): array
    {
        return $this->forages($companyId)
            ->when($onlyActive, fn (Builder $q) => $q->where('is_active', true))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(fn (Forage $model) => ForageMapper::toEntity($model))
            ->all();
    }

    public function existingIds(array $ids, int $companyId): array
    {
        return $this->forages($companyId)->whereIn('id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    public function create(ForageEntity $forage): ForageEntity
    {
        return ForageMapper::toEntity(Forage::withoutGlobalScopes()->create(ForageMapper::toAttributes($forage)));
    }

    public function save(ForageEntity $forage): ForageEntity
    {
        $model = $this->forages($forage->companyId)->findOrFail($forage->id);
        $model->update(ForageMapper::toAttributes($forage));

        return ForageMapper::toEntity($model);
    }

    public function nameTaken(int $companyId, string $name, ?int $exceptId = null): bool
    {
        // "Alfalfa" and "alfalfa" are the same plant, whatever the engine's collation.
        return $this->forages($companyId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($exceptId !== null, fn (Builder $q) => $q->where('id', '!=', $exceptId))->exists();
    }

    private function forages(int $companyId): Builder
    {
        return Forage::withoutGlobalScopes()->where('company_id', $companyId);
    }
}
