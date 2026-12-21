<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\PaddockMapper;
use App\Core\Entities\BatchPaddockStayEntity;
use App\Core\Entities\PaddockEntity;
use App\Core\Enums\PaddockStayExitSource;
use App\Core\Enums\PaddockStaySource;
use App\Core\Interfaces\IPaddockRepository;
use App\Core\ValueObjects\PaddockBatch;
use App\Core\ValueObjects\PaddockCategoryWeight;
use App\Core\ValueObjects\TerminalBatchTypes;
use App\Core\ValueObjects\PaddockOccupant;
use App\Models\BatchPaddockStay;
use App\Models\Caravan;
use App\Models\Paddock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Every query filters by company explicitly: moves also run from observers and jobs, without a
 * request context.
 */
class EloquentPaddockRepository implements IPaddockRepository
{
    /** A row of a weighing: one sex of a category of both sexes, or the whole category (null). */
    private const ROW_SEX = "CASE WHEN animal_categories.sex = 'BOTH' THEN caravans.sex END";

    public function findById(int $id, int $companyId): ?PaddockEntity
    {
        $model = $this->withMeasuredArea($companyId)->find($id);

        return $model ? PaddockMapper::toEntity($model) : null;
    }

    public function findForUpdate(int $id, int $companyId): ?PaddockEntity
    {
        $model = $this->paddocks($companyId)->lockForUpdate()->find($id);

        return $model ? PaddockMapper::toEntity($model) : null;
    }

    public function findAll(int $companyId, bool $onlyActive = false): array
    {
        return $this->withMeasuredArea($companyId)
            ->when($onlyActive, fn (Builder $q) => $q->where('paddocks.is_active', true))
            ->orderByDesc('paddocks.is_active')
            ->orderBy('paddocks.name')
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

        // Read again so the answer carries the measured hectares of its outline.
        return $this->findById((int) $model->id, $paddock->companyId) ?? PaddockMapper::toEntity($model);
    }

    public function nameTaken(int $companyId, string $name, ?int $exceptId = null): bool
    {
        // "Sur" and "sur" are the same paddock, whatever the engine's collation.
        return $this->paddocks($companyId)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->when($exceptId !== null, fn (Builder $q) => $q->where('id', '!=', $exceptId))->exists();
    }

    public function codeTaken(int $companyId, string $code, ?int $exceptId = null): bool
    {
        return $this->paddocks($companyId)->where('code', $code)
            ->when($exceptId !== null, fn (Builder $q) => $q->where('id', '!=', $exceptId))->exists();
    }

    public function findBatch(int $batchId, int $companyId): ?PaddockBatch
    {
        $row = $this->batchRows($companyId)->where('batches.id', $batchId)->first();

        return $row ? $this->toPaddockBatch($row) : null;
    }

    public function batchesIn(int $paddockId, int $companyId): array
    {
        return $this->batchRows($companyId)
            ->join('batch_paddock_stays as bps', function ($join) use ($paddockId) {
                $join->on('bps.batch_id', '=', 'batches.id')->whereNull('bps.left_on')->where('bps.paddock_id', '=', $paddockId);
            })
            ->orderBy('bps.entered_on')
            ->orderBy('batches.name')
            ->get()
            ->map(fn (object $row) => $this->toPaddockBatch($row))
            ->all();
    }

    public function occupants(int $companyId): array
    {
        return $this->batchRows($companyId)
            ->join('batch_paddock_stays as bps', function ($join) {
                $join->on('bps.batch_id', '=', 'batches.id')->whereNull('bps.left_on');
            })
            ->addSelect(['bps.paddock_id', 'bps.entered_on'])
            ->orderBy('bps.entered_on')
            ->orderBy('batches.name')
            ->get()
            ->map(fn (object $row) => new PaddockOccupant((int) $row->paddock_id, substr((string) $row->entered_on, 0, 10), $this->toPaddockBatch($row)))
            ->all();
    }

    public function categoryWeightsByPaddock(int $companyId): array
    {
        $sexes = [];
        foreach ($this->residentWeights($companyId)
            ->where('animal_categories.sex', 'BOTH')
            ->groupBy('bps.paddock_id', 'caravans.category_id', 'animal_categories.name', 'caravans.sex')
            ->orderByDesc('row_sex')
            ->get(['bps.paddock_id', 'caravans.category_id', 'animal_categories.name', DB::raw('caravans.sex as row_sex'), ...$this->weightColumns()]) as $row) {
            $sexes[(int) $row->paddock_id][(int) $row->category_id][] = $this->categoryWeight($row, sex: $row->row_sex);
        }

        $byPaddock = [];
        foreach ($this->residentWeights($companyId)->groupBy('bps.paddock_id', 'caravans.category_id', 'animal_categories.name')
            ->orderByDesc('total')
            ->get(['bps.paddock_id', 'caravans.category_id', 'animal_categories.name', ...$this->weightColumns()]) as $row) {
            $byPaddock[(int) $row->paddock_id][] = $this->categoryWeight(
                $row,
                sexes: $sexes[(int) $row->paddock_id][(int) $row->category_id] ?? [],
            );
        }

        return $byPaddock;
    }

    public function categoryWeightsByBatch(int $paddockId, int $companyId): array
    {
        return $this->residentWeights($companyId)
            ->join('batches', 'batches.id', '=', 'caravans.batch_id')
            ->where('bps.paddock_id', $paddockId)
            ->groupBy('caravans.batch_id', 'batches.name', 'caravans.category_id', 'animal_categories.name', DB::raw(self::ROW_SEX))
            ->orderBy('batches.name')
            ->orderByDesc('total')
            ->orderByDesc('row_sex')
            ->get(['caravans.batch_id', 'batches.name as batch_name', 'caravans.category_id', 'animal_categories.name', DB::raw(self::ROW_SEX.' as row_sex'), ...$this->weightColumns()])
            ->map(fn ($row): PaddockCategoryWeight => $this->categoryWeight($row, (int) $row->batch_id, (string) $row->batch_name, $row->row_sex))
            ->values()
            ->all();
    }

    /** The animals in possession grazing a paddock today, with their category and current weight. */
    private function residentWeights(int $companyId): \Illuminate\Database\Eloquent\Builder
    {
        return Caravan::withoutGlobalScopes()
            ->inPossession()
            ->resident()
            ->join('batch_paddock_stays as bps', function ($join) use ($companyId) {
                $join->on('bps.batch_id', '=', 'caravans.batch_id')
                    ->whereNull('bps.left_on')
                    ->where('bps.company_id', $companyId);
            })
            ->leftJoin('animal_categories', 'animal_categories.id', '=', 'caravans.category_id')
            ->leftJoin('caravan_weights', function ($join) {
                $join->on('caravan_weights.caravan_id', '=', 'caravans.id')->where('caravan_weights.current', true);
            });
    }

    /** @return list<\Illuminate\Contracts\Database\Query\Expression> */
    private function weightColumns(): array
    {
        return [
            DB::raw('COUNT(*) as total'),
            DB::raw('COUNT(caravan_weights.id) as weighed'),
            DB::raw('AVG(caravan_weights.weight) as average'),
            DB::raw('SUM(caravan_weights.weight) as total_kg'),
        ];
    }

    /** @param list<PaddockCategoryWeight> $sexes */
    private function categoryWeight(object $row, ?int $batchId = null, ?string $batchName = null, ?string $sex = null, array $sexes = []): PaddockCategoryWeight
    {
        return new PaddockCategoryWeight(
            $row->category_id !== null ? (int) $row->category_id : null,
            $row->name !== null ? (string) $row->name : null,
            (int) $row->total,
            (int) $row->weighed,
            $row->average !== null ? round((float) $row->average, 2) : null,
            $batchId,
            $batchName,
            $sex,
            $row->total_kg !== null ? round((float) $row->total_kg, 2) : null,
            $sexes,
        );
    }

    public function batchesWithoutPaddock(int $companyId): array
    {
        return $this->batchRows($companyId)
            ->whereNull('batches.farm_id')
            ->where('batches.is_active', true)
            ->where(fn ($q) => $q->where('batches.is_system', false)->orWhere('batch_types.code', PaddockBatch::QUARANTINE))
            ->where(fn ($q) => $q->whereNull('batch_types.code')->orWhereNotIn('batch_types.code', TerminalBatchTypes::ALL))
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')->from('batch_paddock_stays as bps')->whereColumn('bps.batch_id', 'batches.id')->whereNull('bps.left_on');
            })
            ->orderBy('batches.name')
            ->get()
            ->map(fn (object $row) => $this->toPaddockBatch($row))
            ->all();
    }

    public function caravanCount(int $batchId): int
    {
        return DB::table('caravans')->where('batch_id', $batchId)->count();
    }

    public function sourceBatchesOf(array $caravanIds, int $companyId): array
    {
        if ($caravanIds === []) {
            return [];
        }

        $leaving = DB::table('caravans')
            ->where('company_id', $companyId)
            ->whereIn('id', $caravanIds)
            ->whereNotNull('batch_id')
            ->groupBy('batch_id')
            ->selectRaw('batch_id, COUNT(*) as leaving')
            ->pluck('leaving', 'batch_id');

        $totals = DB::table('caravans')
            ->whereIn('batch_id', $leaving->keys()->all())
            ->groupBy('batch_id')
            ->selectRaw('batch_id, COUNT(*) as total')
            ->pluck('total', 'batch_id');

        return $leaving->map(fn ($count, $batchId) => [
            'batch_id' => (int) $batchId,
            'leaving' => (int) $count,
            'total' => (int) ($totals[$batchId] ?? 0),
        ])->values()->all();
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
        return $this->history($companyId)->where('paddock_id', $paddockId)
            // Where each batch went: the stay of the same batch that opened the day this one closed by a move.
            ->addSelect(['went_to_paddock_name' => DB::table('batch_paddock_stays as next')
                ->join('paddocks', 'paddocks.id', '=', 'next.paddock_id')
                ->whereColumn('next.batch_id', 'batch_paddock_stays.batch_id')
                ->whereColumn('next.entered_on', 'batch_paddock_stays.left_on')
                ->whereColumn('next.paddock_id', '!=', 'batch_paddock_stays.paddock_id')
                ->where('batch_paddock_stays.exit_source', PaddockStayExitSource::MOVED->value)
                ->orderByDesc('next.id')
                ->limit(1)
                ->select('paddocks.name')])
            ->get()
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

    private function batchRows(int $companyId): QueryBuilder
    {
        return DB::table('batches')
            ->leftJoin('batch_types', 'batch_types.id', '=', 'batches.batch_type_id')
            ->where('batches.company_id', $companyId)
            ->select([
                'batches.id', 'batches.name', 'batches.is_active', 'batches.is_system', 'batches.farm_id',
                'batches.is_confined', 'batches.caravans_count', 'batches.total_weight', 'batch_types.code as type_code',
            ]);
    }

    private function toPaddockBatch(object $row): PaddockBatch
    {
        return new PaddockBatch(
            id: (int) $row->id,
            name: (string) $row->name,
            typeCode: $row->type_code !== null ? (string) $row->type_code : null,
            isActive: (bool) $row->is_active,
            isSystem: (bool) $row->is_system,
            isExternal: $row->farm_id !== null,
            isConfined: $row->is_confined !== null ? (bool) $row->is_confined : null,
            heads: (int) ($row->caravans_count ?? 0),
            totalKg: $row->total_weight !== null ? (float) $row->total_weight : null,
        );
    }

    private function paddocks(int $companyId): Builder
    {
        return Paddock::withoutGlobalScopes()->where('paddocks.company_id', $companyId);
    }

    /** Paddocks plus the hectares of their current outline (DI1); never the polygon. */
    private function withMeasuredArea(int $companyId): Builder
    {
        return $this->paddocks($companyId)
            ->leftJoin('paddock_boundaries as current_boundary', 'current_boundary.current_paddock_id', '=', 'paddocks.id')
            ->select('paddocks.*', 'current_boundary.area_ha as measured_area_ha');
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
