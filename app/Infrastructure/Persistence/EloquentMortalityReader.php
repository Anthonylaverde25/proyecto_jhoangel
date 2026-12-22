<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Interfaces\IMortalityReader;
use App\Infrastructure\Persistence\Support\BatchActivityAt;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class EloquentMortalityReader implements IMortalityReader
{
    public function deaths(int $companyId, ?string $from, ?string $to, ?int $batchId, ?int $causeId): array
    {
        $rows = DB::table('caravan_deaths as d')
            ->join('caravans as c', 'c.id', '=', 'd.caravan_id')
            ->leftJoin('death_causes as dc', 'dc.id', '=', 'd.death_cause_id')
            ->leftJoin('batches as b', 'b.id', '=', 'd.from_batch_id')
            ->leftJoin('activities as a', 'a.id', '=', DB::raw(BatchActivityAt::sql('b', 'd.death_date', createdAt: 'd.created_at')))
            ->leftJoin('animal_categories as ac', 'ac.id', '=', 'c.category_id')
            ->leftJoin('caravan_lineage as l', 'l.caravan_id', '=', 'c.id')
            ->where('d.company_id', $companyId)
            ->when($from !== null, fn (Builder $q) => $q->where('d.death_date', '>=', $from))
            ->when($to !== null, fn (Builder $q) => $q->where('d.death_date', '<=', $to))
            ->when($batchId !== null, fn (Builder $q) => $q->where('d.from_batch_id', $batchId))
            ->when($causeId !== null, fn (Builder $q) => $q->where('d.death_cause_id', $causeId))
            ->orderByDesc('d.death_date')
            ->orderByDesc('d.id')
            ->get([
                'd.id as death_id', 'c.id as caravan_id', 'c.identification', 'c.sex', 'ac.name as category_name',
                'l.birth_date', 'd.death_date', 'd.death_cause_id as cause_id', 'dc.name as cause_name',
                'd.from_batch_id as batch_id', 'b.name as batch_name', 'a.name as activity_name',
                'd.observations', 'd.source',
            ]);

        return $rows->map(static function (object $r): array {
            $deathDate = substr((string) $r->death_date, 0, 10);
            $ageMonths = null;
            if ($r->birth_date !== null) {
                $diff = (new \DateTimeImmutable(substr((string) $r->birth_date, 0, 10)))->diff(new \DateTimeImmutable($deathDate));
                $ageMonths = $diff->invert === 0 ? $diff->y * 12 + $diff->m : null;
            }

            return [
                'death_id' => (int) $r->death_id,
                'caravan_id' => (int) $r->caravan_id,
                'identification' => $r->identification !== null ? (string) $r->identification : null,
                'sex' => $r->sex !== null ? (string) $r->sex : null,
                'category_name' => $r->category_name,
                'age_months' => $ageMonths,
                'death_date' => $deathDate,
                'cause_id' => (int) $r->cause_id,
                'cause_name' => $r->cause_name,
                'batch_id' => $r->batch_id !== null ? (int) $r->batch_id : null,
                'batch_name' => $r->batch_name,
                'activity_name' => $r->activity_name,
                'observations' => $r->observations,
                'source' => (string) $r->source,
            ];
        })->values()->all();
    }

    public function liveHeads(int $companyId, array $batchIds): array
    {
        // Own animals alive and not sold: an own batch (no external farm) or none.
        $live = DB::table('caravans as c')
            ->leftJoin('batches as b', 'b.id', '=', 'c.batch_id')
            ->where('c.company_id', $companyId)
            ->whereNull('b.farm_id')
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('caravan_deaths')->whereColumn('caravan_deaths.caravan_id', 'c.id'))
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')->from('exit_order_animals')->whereColumn('exit_order_animals.caravan_id', 'c.id')->where('exit_order_animals.status', 'EXITED'));

        $byBatch = $batchIds === [] ? [] : (clone $live)
            ->whereIn('c.batch_id', $batchIds)
            ->groupBy('c.batch_id')
            ->pluck(DB::raw('count(*) as n'), 'c.batch_id')
            ->mapWithKeys(fn ($n, $id) => [(int) $id => (int) $n])
            ->all();

        return ['total' => (int) $live->count(), 'by_batch' => $byBatch];
    }
}
