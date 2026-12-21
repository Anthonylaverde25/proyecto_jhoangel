<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\PaddockBoundaryMapper;
use App\Core\Entities\PaddockBoundaryEntity;
use App\Core\Interfaces\IPaddockBoundaryRepository;
use App\Core\ValueObjects\PaddockBoundaryView;
use App\Models\PaddockBoundary;
use Illuminate\Database\Eloquent\Builder;

class EloquentPaddockBoundaryRepository implements IPaddockBoundaryRepository
{
    public function currentOf(int $paddockId, int $companyId): ?PaddockBoundaryEntity
    {
        $model = $this->current($companyId)->where('current_paddock_id', $paddockId)->first();

        return $model ? PaddockBoundaryMapper::toEntity($model) : null;
    }

    public function create(PaddockBoundaryEntity $boundary): PaddockBoundaryEntity
    {
        $model = PaddockBoundary::withoutGlobalScopes()->create(PaddockBoundaryMapper::toAttributes($boundary));

        return PaddockBoundaryMapper::toEntity($model->refresh());
    }

    public function supersede(PaddockBoundaryEntity $boundary): void
    {
        // Only the current version moves, and only once: the row is never edited otherwise.
        $this->current($boundary->companyId)
            ->whereKey($boundary->id)
            ->update(['current_paddock_id' => null, 'superseded_at' => $boundary->supersededAt ?? now()]);
    }

    public function currentView(int $paddockId, int $companyId): ?PaddockBoundaryView
    {
        $model = $this->current($companyId)->with(['paddock', 'author'])->where('current_paddock_id', $paddockId)->first();

        return $model ? PaddockBoundaryMapper::toView($model) : null;
    }

    public function currentViews(int $companyId): array
    {
        return $this->current($companyId)
            ->with(['paddock', 'author'])
            ->orderBy('paddock_id')
            ->get()
            ->map(fn (PaddockBoundary $model) => PaddockBoundaryMapper::toView($model))
            ->all();
    }

    public function otherCentroids(int $companyId, int $exceptPaddockId): array
    {
        return $this->current($companyId)
            ->where('current_paddock_id', '!=', $exceptPaddockId)
            ->get(['centroid_lng', 'centroid_lat'])
            ->map(fn (PaddockBoundary $model) => [(float) $model->centroid_lng, (float) $model->centroid_lat])
            ->all();
    }

    private function current(int $companyId): Builder
    {
        return PaddockBoundary::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereNotNull('current_paddock_id');
    }
}
