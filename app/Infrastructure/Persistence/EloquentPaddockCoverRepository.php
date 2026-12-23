<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\PaddockCoverMapper;
use App\Core\Entities\PaddockCoverEntity;
use App\Core\Interfaces\IPaddockCoverRepository;
use App\Models\PaddockCoverForage;
use App\Models\PaddockForageCover;
use Illuminate\Database\Eloquent\Builder;

/** The company filter is always explicit, so the eager loads leave the request's scope out too. */
class EloquentPaddockCoverRepository implements IPaddockCoverRepository
{
    public function ofPaddock(int $paddockId, int $companyId): array
    {
        return $this->withForages($companyId)
            ->where('paddock_id', $paddockId)
            // Nulls go last in both engines when descending.
            ->orderByDesc('started_on')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PaddockForageCover $model) => PaddockCoverMapper::toEntity($model))
            ->all();
    }

    public function currentByPaddock(int $companyId): array
    {
        $byPaddock = [];
        foreach ($this->withForages($companyId)->whereNull('ended_on')->get() as $model) {
            $byPaddock[(int) $model->paddock_id] = PaddockCoverMapper::toEntity($model);
        }

        return $byPaddock;
    }

    public function create(PaddockCoverEntity $cover): PaddockCoverEntity
    {
        $model = PaddockForageCover::withoutGlobalScopes()->create(PaddockCoverMapper::toAttributes($cover));
        foreach ($cover->forages as $forage) {
            PaddockCoverForage::withoutGlobalScopes()->create([
                'company_id' => $cover->companyId,
                'paddock_forage_cover_id' => $model->id,
                'forage_id' => $forage->forageId,
                'sown_on' => $forage->sownOn,
            ]);
        }

        return PaddockCoverMapper::toEntity($this->withForages($cover->companyId)->findOrFail($model->id));
    }

    public function close(int $coverId, int $companyId, string $endedOn): void
    {
        $this->covers($companyId)->whereKey($coverId)->update(['ended_on' => $endedOn]);
    }

    public function reopen(int $coverId, int $companyId): void
    {
        $this->covers($companyId)->whereKey($coverId)->update(['ended_on' => null]);
    }

    public function delete(int $coverId, int $companyId): void
    {
        // Its forages go with it (cascade).
        $this->covers($companyId)->whereKey($coverId)->delete();
    }

    private function covers(int $companyId): Builder
    {
        return PaddockForageCover::withoutGlobalScopes()->where('company_id', $companyId);
    }

    private function withForages(int $companyId): Builder
    {
        return $this->covers($companyId)->with([
            'coverForages' => fn ($q) => $q->withoutGlobalScopes(),
            'coverForages.forage' => fn ($q) => $q->withoutGlobalScopes(),
        ]);
    }
}
