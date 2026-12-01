<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\AnimalSex;
use App\Core\Interfaces\ICalvingProgressRepository;
use App\Core\ValueObjects\AnimalLabel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DatabaseCalvingProgressRepository implements ICalvingProgressRepository
{
    private const STILLBORN_REASON = 'STILLBORN';

    public function pendingFemales(int $companyId, ?int $batchId): array
    {
        return DB::table('caravan_gestations as g')
            ->join('caravans as c', 'c.id', '=', 'g.caravan_id')
            ->leftJoin('batches as b', 'b.id', '=', 'c.batch_id')
            ->leftJoin('service_orders as so', 'so.id', '=', 'g.service_order_id')
            ->where('g.is_current', true)
            ->where('c.company_id', $companyId)
            ->where('c.sex', AnimalSex::FEMALE->value)
            ->whereNotExists(fn (Builder $q) => $this->dead($q, 'c.id'))
            ->when($batchId !== null, fn (Builder $q) => $q->where('c.batch_id', $batchId))
            ->orderByRaw('g.estimated_due_date is null')
            ->orderBy('g.estimated_due_date')
            ->orderBy('c.identification')
            ->get(['c.id', 'c.identification', 'c.batch_id', 'b.name as batch_name', 'g.estimated_due_date', 'g.calving_overdue_reported_at', 'so.code as so_code', 'so.status as so_status'])
            ->map(fn (object $r): array => [
                'caravan_id' => (int) $r->id,
                'identification' => $r->identification !== null ? (string) $r->identification : null,
                'batch_id' => $r->batch_id !== null ? (int) $r->batch_id : null,
                'batch_name' => $r->batch_name !== null ? (string) $r->batch_name : null,
                'due_date' => $this->day($r->estimated_due_date),
                'overdue_reported_at' => $this->day($r->calving_overdue_reported_at),
                'service_order_code' => $r->so_code !== null ? (string) $r->so_code : null,
                'service_order_status' => $r->so_status !== null ? (string) $r->so_status : null,
            ])
            ->values()
            ->all();
    }

    public function calvings(int $companyId, ?int $batchId, string $from, string $to): array
    {
        $rows = DB::table('caravan_gestations as g')
            ->join('caravans as m', 'm.id', '=', 'g.caravan_id')
            ->leftJoin('gestation_loss_reasons as lr', 'lr.id', '=', 'g.loss_reason_id')
            ->leftJoin('birth_order_animals as boa', 'boa.gestation_id', '=', 'g.id')
            // The batch she calved in: the order's line, or (loaded without an order) her current one.
            ->leftJoin('batches as b', 'b.id', '=', DB::raw('coalesce(boa.source_batch_id, m.batch_id)'))
            ->leftJoin('caravan_lineage as l', 'l.gestation_id', '=', 'g.id')
            ->leftJoin('caravans as calf', 'calf.id', '=', 'l.caravan_id')
            ->where('g.is_current', false)
            ->where('m.company_id', $companyId)
            // The day after `to`, exclusive: right whether end_date is stored as a date or a datetime.
            ->where('g.end_date', '>=', $from)
            ->where('g.end_date', '<', (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d'))
            ->where(fn (Builder $q) => $q->where('g.success', true)->orWhere('lr.code', self::STILLBORN_REASON))
            ->when($batchId !== null, fn (Builder $q) => $q->whereRaw('coalesce(boa.source_batch_id, m.batch_id) = ?', [$batchId]))
            ->orderBy('g.end_date')
            ->orderBy('m.identification')
            ->get([
                'g.id as gestation_id', 'g.success', 'g.end_date', 'm.id as mother_id', 'm.identification as mother_identification',
                'b.id as batch_id', 'b.name as batch_name', 'boa.outcome', 'calf.id as calf_id',
                'calf.identification as calf_identification', 'calf.sex as calf_sex',
            ]);

        // Twins share a gestation: one calving, its first calf.
        $calvings = [];
        foreach ($rows as $r) {
            $id = (int) $r->gestation_id;
            if (isset($calvings[$id])) {
                continue;
            }
            $calvings[$id] = [
                'gestation_id' => $id,
                'mother_id' => (int) $r->mother_id,
                'mother_identification' => $r->mother_identification !== null ? (string) $r->mother_identification : null,
                'batch_id' => $r->batch_id !== null ? (int) $r->batch_id : null,
                'batch_name' => $r->batch_name !== null ? (string) $r->batch_name : null,
                'birth_date' => (string) $this->day($r->end_date),
                'outcome' => $r->outcome !== null ? (string) $r->outcome : ((bool) $r->success ? 'LIVE' : 'STILLBORN'),
                'calf_id' => $r->calf_id !== null ? (int) $r->calf_id : null,
                'calf_identification' => $r->calf_identification !== null ? (string) $r->calf_identification : null,
                'calf_sex' => $r->calf_sex !== null ? (string) $r->calf_sex : null,
            ];
        }

        return array_values($calvings);
    }

    public function untaggedCalves(int $companyId, ?int $batchId): array
    {
        return DB::table('caravans as calf')
            ->join('caravan_lineage as l', 'l.caravan_id', '=', 'calf.id')
            ->leftJoin('caravans as m', 'm.id', '=', 'l.mother_id')
            ->leftJoin('batches as b', 'b.id', '=', 'calf.batch_id')
            ->where('calf.company_id', $companyId)
            ->whereNull('calf.identification')
            // A calf that died before being tagged is never tagged.
            ->whereNotExists(fn (Builder $q) => $this->dead($q, 'calf.id'))
            ->when($batchId !== null, fn (Builder $q) => $q->where('calf.batch_id', $batchId))
            ->orderBy('l.birth_date')
            ->orderBy('m.identification')
            ->get(['calf.id', 'calf.sex', 'l.birth_date', 'm.identification as mother_identification', 'calf.batch_id', 'b.name as batch_name'])
            ->map(fn (object $r): array => [
                'calf_id' => (int) $r->id,
                'label' => AnimalLabel::of(null, $r->mother_identification !== null ? (string) $r->mother_identification : null, $r->sex !== null ? (string) $r->sex : null),
                'sex' => $r->sex !== null ? (string) $r->sex : null,
                'birth_date' => (string) $this->day($r->birth_date),
                'mother_identification' => $r->mother_identification !== null ? (string) $r->mother_identification : null,
                'batch_id' => $r->batch_id !== null ? (int) $r->batch_id : null,
                'batch_name' => $r->batch_name !== null ? (string) $r->batch_name : null,
            ])
            ->values()
            ->all();
    }

    private function dead(Builder $query, string $column): Builder
    {
        return $query->select(DB::raw(1))->from('caravan_deaths')->whereColumn('caravan_deaths.caravan_id', $column);
    }

    private function day(mixed $value): ?string
    {
        return $value !== null ? substr((string) $value, 0, 10) : null;
    }
}
