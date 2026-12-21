<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Interfaces\IPaternityRepository;
use App\Core\ValueObjects\SireFacts;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class EloquentPaternityRepository implements IPaternityRepository
{
    public function findCalves(int $companyId, ?int $serviceOrderId = null, ?string $search = null, ?array $calfIds = null): array
    {
        $rows = DB::table('caravan_lineage as l')
            ->join('caravans as calf', 'calf.id', '=', 'l.caravan_id')
            ->leftJoin('caravans as mother', 'mother.id', '=', 'l.mother_id')
            ->leftJoin('batches as b', 'b.id', '=', 'calf.batch_id')
            ->leftJoin('caravan_gestations as g', 'g.id', '=', 'l.gestation_id')
            ->leftJoin('service_orders as so', 'so.id', '=', 'g.service_order_id')
            ->where('calf.company_id', $companyId)
            ->when($calfIds === null, fn ($q) => $q->whereNull('l.father_id')->whereNull('l.semen_sire_id'))
            ->when($calfIds !== null, fn ($q) => $q->whereIn('l.caravan_id', $calfIds))
            ->when($serviceOrderId !== null, fn ($q) => $q->where('so.id', $serviceOrderId))
            ->when($search !== null && trim($search) !== '', function ($q) use ($search) {
                $like = '%' . trim((string) $search) . '%';
                $q->where(fn ($w) => $w->where('calf.identification', 'like', $like)->orWhere('mother.identification', 'like', $like));
            })
            ->orderBy('so.code')
            ->orderBy('l.birth_date')
            ->orderBy('mother.identification')
            ->get([
                'l.caravan_id as calf_id',
                'calf.identification as calf_identification',
                'calf.sex as calf_sex',
                'l.birth_date',
                'l.father_id',
                'l.semen_sire_id',
                'l.mother_id',
                'mother.identification as mother_identification',
                'calf.batch_id',
                'b.name as batch_name',
                'l.gestation_id',
                'so.id as service_order_id',
                'so.code as service_order_code',
            ]);

        $siresByGestation = DB::table('gestation_sires as gs')
            ->leftJoin('caravans as bull', 'bull.id', '=', 'gs.sire_id')
            ->leftJoin('semen_sires as ss', 'ss.id', '=', 'gs.semen_sire_id')
            ->whereIn('gs.gestation_id', $rows->pluck('gestation_id')->filter()->unique()->all())
            ->orderByRaw('COALESCE(bull.identification, ss.name)')
            ->get([
                'gs.gestation_id',
                'gs.sire_id',
                'gs.semen_sire_id',
                'bull.identification as bull_identification',
                'ss.name as semen_sire_name',
            ])
            ->groupBy('gestation_id');

        return $rows->map(fn ($row): array => [
            'calf_id' => (int) $row->calf_id,
            'calf_identification' => $row->calf_identification,
            'calf_sex' => $row->calf_sex,
            'birth_date' => substr((string) $row->birth_date, 0, 10),
            'father_id' => $row->father_id !== null ? (int) $row->father_id : null,
            'semen_sire_id' => $row->semen_sire_id !== null ? (int) $row->semen_sire_id : null,
            'mother_id' => (int) $row->mother_id,
            'mother_identification' => $row->mother_identification,
            'batch_id' => $row->batch_id !== null ? (int) $row->batch_id : null,
            'batch_name' => $row->batch_name,
            'gestation_id' => $row->gestation_id !== null ? (int) $row->gestation_id : null,
            'service_order_id' => $row->service_order_id !== null ? (int) $row->service_order_id : null,
            'service_order_code' => $row->service_order_code,
            'gestation_sires' => ($siresByGestation[$row->gestation_id] ?? collect())
                ->map(fn ($sire): array => $sire->sire_id !== null
                    ? [
                        'type' => 'caravan',
                        'id' => (int) $sire->sire_id,
                        'semen_sire_id' => null,
                        'identification' => (string) $sire->bull_identification,
                    ]
                    : [
                        'type' => 'semen_sire',
                        'id' => null,
                        'semen_sire_id' => (int) $sire->semen_sire_id,
                        'identification' => (string) $sire->semen_sire_name,
                    ])
                ->values()
                ->all(),
        ])->all();
    }

    public function findExpectedCalves(int $companyId, array $motherIds, string $birthDate): array
    {
        $ids = array_values(array_unique(array_map('intval', $motherIds)));
        if ($ids === []) {
            return [];
        }

        $mothers = DB::table('caravans as mother')
            ->leftJoin('caravan_gestations as g', function ($join): void {
                $join->on('g.caravan_id', '=', 'mother.id')->where('g.is_current', true);
            })
            ->where('mother.company_id', $companyId)
            ->whereIn('mother.id', $ids)
            ->get(['mother.id as mother_id', 'mother.identification as mother_identification', 'g.id as gestation_id', 'g.service_order_id']);

        $sires = DB::table('gestation_sires as gs')
            ->leftJoin('caravans as bull', 'bull.id', '=', 'gs.sire_id')
            ->leftJoin('semen_sires as ss', 'ss.id', '=', 'gs.semen_sire_id')
            ->whereIn('gs.gestation_id', $mothers->pluck('gestation_id')->filter()->unique()->all())
            ->get(['gs.gestation_id', 'gs.sire_id', 'gs.semen_sire_id', 'gs.is_confirmed', 'bull.identification as bull_identification', 'ss.name as semen_sire_name'])
            ->groupBy('gestation_id');

        $rows = [];
        foreach ($mothers as $mother) {
            $gestationSires = $mother->gestation_id !== null ? ($sires[$mother->gestation_id] ?? collect()) : collect();
            $confirmed = $gestationSires->first(fn ($sire): bool => (bool) $sire->is_confirmed);
            $rows[(int) $mother->mother_id] = [
                'calf_id' => null,
                'birth_date' => $birthDate,
                'father_id' => $confirmed?->sire_id !== null ? (int) $confirmed->sire_id : null,
                'semen_sire_id' => $confirmed !== null && $confirmed->sire_id === null ? (int) $confirmed->semen_sire_id : null,
                'mother_id' => (int) $mother->mother_id,
                'mother_identification' => $mother->mother_identification,
                'gestation_id' => $mother->gestation_id !== null ? (int) $mother->gestation_id : null,
                'service_order_id' => $mother->service_order_id !== null ? (int) $mother->service_order_id : null,
                'gestation_sires' => $gestationSires
                    ->map(fn ($sire): array => $sire->sire_id !== null
                        ? ['type' => 'caravan', 'id' => (int) $sire->sire_id, 'semen_sire_id' => null, 'identification' => (string) $sire->bull_identification]
                        : ['type' => 'semen_sire', 'id' => null, 'semen_sire_id' => (int) $sire->semen_sire_id, 'identification' => (string) $sire->semen_sire_name])
                    ->values()
                    ->all(),
            ];
        }

        return $rows;
    }

    public function findBullStays(array $serviceOrderIds): array
    {
        $stays = [];
        $rows = DB::table('service_order_males as m')
            ->join('caravans as bull', 'bull.id', '=', 'm.male_caravan_id')
            ->whereIn('m.service_order_id', $serviceOrderIds)
            ->get(['m.service_order_id', 'm.male_caravan_id', 'bull.identification', 'm.joined_at', 'm.retired_at']);

        foreach ($rows as $row) {
            $stays[(int) $row->service_order_id][(int) $row->male_caravan_id] = [
                'identification' => (string) $row->identification,
                'joined_at' => $row->joined_at !== null ? substr((string) $row->joined_at, 0, 10) : null,
                'retired_at' => $row->retired_at !== null ? substr((string) $row->retired_at, 0, 10) : null,
            ];
        }

        return $stays;
    }

    public function findInseminationEvents(array $serviceOrderIds): array
    {
        if ($serviceOrderIds === []) {
            return [];
        }

        $events = [];
        $rows = DB::table('service_order_inseminations as i')
            ->join('item_semen_details as d', 'd.item_id', '=', 'i.item_id')
            ->join('semen_sires as s', 's.id', '=', 'd.semen_sire_id')
            ->leftJoin('caravans as own', 'own.id', '=', 's.caravan_id')
            ->whereIn('i.service_order_id', $serviceOrderIds)
            ->whereNull('i.voided_at')
            ->orderBy('i.inseminated_on')
            ->get([
                'i.service_order_id',
                'i.female_caravan_id',
                'i.inseminated_on',
                's.id as semen_sire_id',
                's.name as sire_name',
                's.caravan_id',
                'own.identification as caravan_identification',
            ]);

        foreach ($rows as $row) {
            $key = "{$row->service_order_id}:{$row->female_caravan_id}";
            $events[$key][] = [
                'inseminated_on' => substr((string) $row->inseminated_on, 0, 10),
                'semen_sire_id' => (int) $row->semen_sire_id,
                'sire_name' => (string) $row->sire_name,
                'caravan_id' => $row->caravan_id !== null ? (int) $row->caravan_id : null,
                'caravan_identification' => $row->caravan_identification !== null ? (string) $row->caravan_identification : null,
            ];
        }

        return $events;
    }

    public function findSireOptions(int $companyId): array
    {
        return $this->sireFactsQuery()
            ->where('c.company_id', $companyId)
            ->where('c.sex', 'M')
            ->whereNotNull('c.identification')
            // Same "own" scope as the herd list: no batch, or a batch of our own farms.
            ->where(fn ($q) => $q->whereNull('c.batch_id')->orWhereNull('b.farm_id'))
            ->orderBy('c.identification')
            ->get()
            ->map(fn ($row): SireFacts => $this->toSireFacts($row))
            ->all();
    }

    public function findSireFacts(array $maleIds): array
    {
        if ($maleIds === []) {
            return [];
        }

        $facts = [];
        foreach ($this->sireFactsQuery()->whereIn('c.id', array_values(array_unique($maleIds)))->get() as $row) {
            $facts[(int) $row->id] = $this->toSireFacts($row);
        }

        return $facts;
    }

    private function sireFactsQuery(): Builder
    {
        // The castration in force (a voided one does not count).
        $castrations = DB::table('caravan_castrations')
            ->whereNull('voided_at')
            ->groupBy('caravan_id')
            ->select('caravan_id', DB::raw('MAX(castrated_on) as castrated_on'));

        return DB::table('caravans as c')
            ->leftJoin('batches as b', 'b.id', '=', 'c.batch_id')
            ->leftJoin('animal_categories as ac', 'ac.id', '=', 'c.category_id')
            ->leftJoin('caravan_lineage as l', 'l.caravan_id', '=', 'c.id')
            ->leftJoinSub($castrations, 'cx', 'cx.caravan_id', '=', 'c.id')
            ->select([
                'c.id',
                'c.identification',
                'ac.code as category_code',
                'ac.name as category_name',
                'l.birth_date',
                'cx.castrated_on',
            ]);
    }

    private function toSireFacts(object $row): SireFacts
    {
        return new SireFacts(
            id: (int) $row->id,
            identification: (string) $row->identification,
            categoryCode: $row->category_code !== null ? (string) $row->category_code : null,
            categoryName: $row->category_name !== null ? (string) $row->category_name : null,
            birthDate: $row->birth_date !== null ? substr((string) $row->birth_date, 0, 10) : null,
            castratedOn: $row->castrated_on !== null ? substr((string) $row->castrated_on, 0, 10) : null,
        );
    }

    public function confirm(int $calfId, ?int $fatherId, string $method, ?string $notes, ?int $gestationId, ?int $semenSireId = null): void
    {
        $now = now();

        DB::table('caravan_lineage')->where('caravan_id', $calfId)->update([
            'father_id' => $fatherId,
            'semen_sire_id' => $semenSireId,
            'sire_assigned_at' => $now,
            'sire_identification_method' => $method,
            'sire_notes' => $notes,
            'updated_at' => $now,
        ]);

        if ($gestationId === null) {
            return;
        }

        DB::table('gestation_sires')->where('gestation_id', $gestationId)->update(['is_confirmed' => false, 'updated_at' => $now]);

        $matchColumn = $fatherId !== null ? 'sire_id' : 'semen_sire_id';
        $matchValue = $fatherId ?? $semenSireId;
        $updated = DB::table('gestation_sires')
            ->where('gestation_id', $gestationId)
            ->where($matchColumn, $matchValue)
            ->update(['is_confirmed' => true, 'updated_at' => $now]);

        if ($updated === 0) {
            DB::table('gestation_sires')->insert([
                'gestation_id' => $gestationId,
                'sire_id' => $fatherId,
                'semen_sire_id' => $semenSireId,
                'is_confirmed' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
