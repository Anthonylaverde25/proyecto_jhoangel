<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\PaddockMapper;
use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Entities\PaddockEntity;
use App\Core\Enums\PaddockStayExitSource;
use App\Core\Enums\PaddockStaySource;
use App\Core\Interfaces\IPaddockRepository;
use App\Models\BatchPaddockStay;
use App\Models\Paddock;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every query filters by company explicitly: moves also run from observers and jobs, without a
 * request context.
 */
class EloquentPaddockRepository implements IPaddockRepository
{
    public function findById(int $id, int $companyId): ?PaddockEntity
    {
        $model = $this->paddocks($companyId)->find($id);

        return $model ? PaddockMapper::toEntity($model) : null;
    }

    public function findAll(int $companyId, bool $onlyActive = false): array
    {
        return $this->paddocks($companyId)
            ->when($onlyActive, fn (Builder $q) => $q->where('is_active', true))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(fn (Paddock $model) => PaddockMapper::toEntity($model))
            ->all();
    }

    public function create(PaddockEntity $paddock): PaddockEntity
    {
        $model = Paddock::withoutGlobalScopes()->create(PaddockMapper::toAttributes($paddock));

        return PaddockMapper::toEntity($model);
    }

    public function save(PaddockEntity $paddock): PaddockEntity
    {
        $model = $this->paddocks($paddock->companyId)->findOrFail($paddock->id);
        $model->update(PaddockMapper::toAttributes($paddock));

        return PaddockMapper::toEntity($model);
    }

    public function nameTaken(int $companyId, string $name, ?int $exceptId = null): bool
    {
        return $this->paddocks($companyId)->where('name', $name)
            ->when($exceptId !== null, fn (Builder $q) => $q->where('id', '!=', $exceptId))->exists();
    }

    public function codeTaken(int $companyId, string $code, ?int $exceptId = null): bool
    {
        return $this->paddocks($companyId)->where('code', $code)
            ->when($exceptId !== null, fn (Builder $q) => $q->where('id', '!=', $exceptId))->exists();
    }

    public function openStayOf(int $batchId, int $companyId): ?BatchPaddockStayEntity
    {
        $model = $this->stays($companyId)->with('paddock')->where('batch_id', $batchId)->whereNull('left_on')->first();

        return $model ? PaddockMapper::stayToEntity($model) : null;
    }

    public function lastStayOf(int $batchId, int $companyId): ?BatchPaddockStayEntity
    {
        $model = $this->stays($companyId)->with('paddock')->where('batch_id', $batchId)
            ->orderByRaw('CASE WHEN left_on IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('left_on')->orderByDesc('id')
            ->first();

        return $model ? PaddockMapper::stayToEntity($model) : null;
    }

    public function openStays(int $companyId, ?int $paddockId = null): array
    {
        return $this->stays($companyId)->with(['paddock', 'batch'])->whereNull('left_on')
            ->when($paddockId !== null, fn (Builder $q) => $q->where('paddock_id', $paddockId))
            ->orderBy('entered_on')
            ->get()
            ->map(fn (BatchPaddockStay $model) => PaddockMapper::stayToEntity($model))
            ->all();
    }

    public function staysOfBatch(int $batchId, int $companyId): array
    {
        return $this->history($companyId)->where('batch_id', $batchId)->get()
            ->map(fn (BatchPaddockStay $model) => PaddockMapper::stayToEntity($model))->all();
    }

    public function staysOfPaddock(int $paddockId, int $companyId): array
    {
        return $this->history($companyId)->where('paddock_id', $paddockId)->get()
            ->map(fn (BatchPaddockStay $model) => PaddockMapper::stayToEntity($model))->all();
    }

    public function lastLeftOnByPaddock(int $companyId): array
    {
        $occupied = $this->stays($companyId)->whereNull('left_on')->pluck('paddock_id')->all();

        return $this->stays($companyId)
            ->whereNotNull('left_on')
            ->whereNotIn('paddock_id', $occupied)
            ->groupBy('paddock_id')
            ->selectRaw('paddock_id, MAX(left_on) AS last_left_on')
            ->pluck('last_left_on', 'paddock_id')
            ->map(fn ($date) => substr((string) $date, 0, 10))
            ->all();
    }

    public function openStay(int $companyId, int $batchId, int $paddockId, string $enteredOn, PaddockStaySource $source, ?int $userId): BatchPaddockStayEntity
    {
        $model = BatchPaddockStay::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'batch_id' => $batchId,
            'paddock_id' => $paddockId,
            'entered_on' => $enteredOn,
            'source' => $source->value,
            'moved_by_user_id' => $userId,
        ]);

        return PaddockMapper::stayToEntity($model->load('paddock'));
    }

    public function closeStay(int $stayId, int $companyId, string $leftOn, PaddockStayExitSource $exitSource): void
    {
        $this->stays($companyId)->whereKey($stayId)->update(['left_on' => $leftOn, 'exit_source' => $exitSource->value]);
    }

    public function reopenStay(int $stayId, int $companyId): void
    {
        $this->stays($companyId)->whereKey($stayId)->update(['left_on' => null, 'exit_source' => null]);
    }

    private function paddocks(int $companyId): Builder
    {
        return Paddock::withoutGlobalScopes()->where('company_id', $companyId);
    }

    private function stays(int $companyId): Builder
    {
        return BatchPaddockStay::withoutGlobalScopes()->where('batch_paddock_stays.company_id', $companyId);
    }

    private function history(int $companyId): Builder
    {
        return $this->stays($companyId)->with(['paddock', 'batch'])->orderByDesc('entered_on')->orderByDesc('id');
    }
}
