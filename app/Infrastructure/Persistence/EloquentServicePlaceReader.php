<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\AnimalSex;
use App\Core\Enums\BreedingExclusionReason;
use App\Core\Interfaces\IServicePlaceReader;
use App\Core\ValueObjects\Place\PlaceAnimal;
use App\Core\ValueObjects\SireFacts;
use App\Models\Caravan;
use App\Models\ServiceOrder;
use Illuminate\Support\Facades\DB;

final class EloquentServicePlaceReader implements IServicePlaceReader
{
    public function animalsOf(array $batchIds, int $companyId): array
    {
        if ($batchIds === []) {
            return [];
        }

        // The castration in force (a voided one does not count).
        $castrations = DB::table('caravan_castrations')
            ->whereNull('voided_at')
            ->groupBy('caravan_id')
            ->select('caravan_id', DB::raw('MAX(castrated_on) as castrated_on'));
        $weights = DB::table('caravan_weights')->where('current', true)->groupBy('caravan_id')->select('caravan_id', DB::raw('MAX(weight) as weight'));
        $pregnant = DB::table('caravan_gestations as g')
            ->whereColumn('g.caravan_id', 'caravans.id')
            ->whereRaw('g.is_current = 1');

        $rows = Caravan::withoutGlobalScopes()
            ->inPossession()
            ->where('caravans.company_id', $companyId)
            ->whereIn('caravans.batch_id', $batchIds)
            ->leftJoin('animal_categories as ac', 'ac.id', '=', 'caravans.category_id')
            ->leftJoin('animal_subcategories as sc', 'sc.id', '=', 'caravans.subcategory_id')
            ->leftJoinSub($weights, 'w', 'w.caravan_id', '=', 'caravans.id')
            ->leftJoin('caravan_lineage as l', 'l.caravan_id', '=', 'caravans.id')
            ->leftJoinSub($castrations, 'cx', 'cx.caravan_id', '=', 'caravans.id')
            ->orderBy('caravans.identification')
            ->get([
                'caravans.id',
                'caravans.batch_id',
                'caravans.identification',
                'caravans.sex',
                'caravans.is_breeding_eligible',
                'caravans.breeding_exclusion_reason',
                'caravans.category_id',
                'caravans.subcategory_id',
                'caravans.entry_weight',
                'w.weight as current_weight',
                'sc.code as subcategory_code',
                'ac.code as category_code',
                'ac.name as category_name',
                'ac.is_reproductive',
                'l.caravan_id as lineage_id',
                'l.is_nursing',
                'l.nursing_ended_at',
                'l.birth_date',
                'cx.castrated_on',
                DB::raw('exists (' . $pregnant->selectRaw('1')->toSql() . ') as is_pregnant'),
            ]);

        $byBatch = array_fill_keys($batchIds, []);
        foreach ($rows as $row) {
            $sex = $row->sex instanceof AnimalSex ? $row->sex->value : (string) $row->sex;
            $female = $sex === AnimalSex::FEMALE->value;
            $byBatch[(int) $row->batch_id][] = new PlaceAnimal(
                id: (int) $row->id,
                tag: (string) $row->identification,
                female: $female,
                // Same rule as the serviceable females: no category is not a reason to leave her out.
                reproductiveCategory: $row->is_reproductive === null || (bool) $row->is_reproductive,
                breedingEligible: $row->is_breeding_eligible === null || (bool) $row->is_breeding_eligible,
                exclusionLabel: BreedingExclusionReason::tryFrom((string) $row->breeding_exclusion_reason)?->label(),
                pregnant: (bool) $row->is_pregnant,
                // Without a mother on record nothing says she is at foot.
                nursing: $row->lineage_id !== null ? (bool) $row->is_nursing && $row->nursing_ended_at === null : null,
                sire: $female ? null : new SireFacts(
                    id: (int) $row->id,
                    identification: (string) $row->identification,
                    categoryCode: $row->category_code !== null ? (string) $row->category_code : null,
                    categoryName: $row->category_name !== null ? (string) $row->category_name : null,
                    birthDate: $row->birth_date !== null ? substr((string) $row->birth_date, 0, 10) : null,
                    castratedOn: $row->castrated_on !== null ? substr((string) $row->castrated_on, 0, 10) : null,
                ),
                categoryId: $row->category_id !== null ? (int) $row->category_id : null,
                categoryCode: $row->category_code !== null ? (string) $row->category_code : null,
                subcategoryId: $row->subcategory_id !== null ? (int) $row->subcategory_id : null,
                subcategoryCode: $row->subcategory_code !== null ? (string) $row->subcategory_code : null,
                weight: ((float) ($row->current_weight ?? $row->entry_weight)) ?: null,
            );
        }

        return $byBatch;
    }

    public function plannedPaddockOf(int $serviceOrderId, int $companyId): ?int
    {
        $id = ServiceOrder::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereKey($serviceOrderId)
            ->value('planned_paddock_id');

        return $id !== null ? (int) $id : null;
    }
}
