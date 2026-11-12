<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\ExitOrderAnimalStatus;
use App\Core\Enums\WeighingTypeCode;
use App\Core\Interfaces\IReplacementHeiferReader;
use App\Core\ValueObjects\AnimalLabel;
use App\Core\ValueObjects\TerminalBatchTypes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One query over the heifers of the own herd plus a lookup of their current weights by id. Every
 * join is pinned to the company. The herd is what the herd count uses: caravans without batch or
 * in an own batch (no third-party farm), minus the terminal batches (dead, sold) and, to be safe,
 * any caravan with a death or an exit on record.
 */
class EloquentReplacementHeiferReader implements IReplacementHeiferReader
{
    public const DESTINATION_REPLACEMENT = 'REPLACEMENT';
    public const DESTINATION_UNDECLARED = 'UNDECLARED';

    private const HEIFER = 'VAQUILLONA';
    private const REPLACEMENT_SUBCATEGORY = 'REPOSICION';
    private const REPLACEMENT_BATCH_TYPE = 'GROWING_REPLACEMENT_FEMALES';
    private const BATCH_AVERAGE_TYPES = [WeighingTypeCode::BATCH_AVERAGE->value, WeighingTypeCode::BATCH_CONTROL->value];

    public function heifers(int $companyId, ?int $batchId = null): array
    {
        $rows = DB::table('caravans as c')
            ->join('animal_categories as cat', fn ($join) => $join->on('cat.id', '=', 'c.category_id')->where('cat.code', self::HEIFER))
            ->leftJoin('animal_subcategories as sub', 'sub.id', '=', 'c.subcategory_id')
            ->leftJoin('batches as b', fn ($join) => $join->on('b.id', '=', 'c.batch_id')->where('b.company_id', $companyId))
            ->leftJoin('batch_types as bt', 'bt.id', '=', 'b.batch_type_id')
            ->leftJoin('activities as a', 'a.id', '=', 'b.activity_id')
            ->leftJoin('breeds as br', 'br.id', '=', 'c.breed_id')
            ->leftJoin('caravan_lineage as lin', 'lin.caravan_id', '=', 'c.id')
            ->leftJoin('caravans as mo', fn ($join) => $join->on('mo.id', '=', 'lin.mother_id')->where('mo.company_id', $companyId))
            ->leftJoin('caravans as fa', fn ($join) => $join->on('fa.id', '=', 'lin.father_id')->where('fa.company_id', $companyId))
            ->where('c.company_id', $companyId)
            ->where('c.sex', 'H')
            // Replacement, or no destination declared yet; heifers declared for slaughter stay out.
            ->where(fn (Builder $destination) => $destination->whereNull('c.subcategory_id')->orWhere('sub.code', self::REPLACEMENT_SUBCATEGORY))
            // The own herd: without batch, or in an own batch that is not terminal.
            ->where(fn (Builder $own) => $own->whereNull('c.batch_id')->orWhere(
                fn (Builder $batch) => $batch->whereNotNull('b.id')->whereNull('b.farm_id')
                    ->where(fn (Builder $type) => $type->whereNull('bt.code')->orWhereNotIn('bt.code', TerminalBatchTypes::ALL))
            ))
            ->whereNotExists(fn (Builder $death) => $death->selectRaw('1')->from('caravan_deaths as d')->whereColumn('d.caravan_id', 'c.id'))
            ->whereNotExists(fn (Builder $exit) => $exit->selectRaw('1')->from('exit_order_animals as x')
                ->whereColumn('x.caravan_id', 'c.id')->where('x.status', ExitOrderAnimalStatus::EXITED->value))
            ->when($batchId !== null, fn (Builder $q) => $q->where('c.batch_id', $batchId))
            ->orderBy('lin.birth_date')->orderBy('c.identification')->orderBy('c.id')
            ->select([
                'c.id', 'c.identification', 'c.teeth', 'c.category_id', 'c.subcategory_id', 'c.provider_id', 'c.is_breeding_eligible', 'c.breeding_exclusion_reason',
                'sub.code as subcategory_code',
                'b.id as batch_id', 'b.name as batch_name', 'bt.id as batch_type_id', 'bt.code as batch_type_code', 'bt.name as batch_type_name',
                'a.id as activity_id', 'a.name as activity_name',
                'br.id as breed_id', 'br.name as breed_name',
                'lin.birth_date', 'mo.id as mother_id', 'mo.identification as mother_identification',
                'fa.id as sire_id', 'fa.identification as sire_identification',
            ])
            ->selectSub(fn (Builder $sub) => $sub->from('entry_order_animals as e')->selectRaw('COUNT(*)')->whereColumn('e.caravan_id', 'c.id'), 'entry_lines')
            ->selectSub(fn (Builder $sub) => $sub->from('caravan_weights as w')->select('w.id')
                ->whereColumn('w.caravan_id', 'c.id')->where('w.current', true)
                ->orderByDesc('w.weighing_date')->orderByDesc('w.id')->limit(1), 'weight_id')
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $weights = DB::table('caravan_weights as w')
            ->leftJoin('weighing_types as wt', 'wt.id', '=', 'w.weighing_type_id')
            ->whereIn('w.id', $rows->pluck('weight_id')->filter()->unique()->all())
            ->get(['w.id', 'w.weight', 'w.weighing_date', 'wt.code as type_code'])
            ->keyBy('id')
            ->all();
        $today = CarbonImmutable::today();

        return $rows->map(fn (object $row) => $this->row($row, $weights, $today))->values()->all();
    }

    /**
     * @param array<int, object> $weights
     * @return array<string, mixed>
     */
    private function row(object $row, array $weights, CarbonImmutable $today): array
    {
        $ref = fn (mixed $id, mixed $name) => $id !== null ? ['id' => (int) $id, 'name' => $name] : null;
        $animal = fn (mixed $id, mixed $identification) => $id !== null
            ? ['id' => (int) $id, 'label' => AnimalLabel::of($identification !== null ? (string) $identification : null, null, null)]
            : null;
        $weight = $row->weight_id !== null ? ($weights[(int) $row->weight_id] ?? null) : null;
        $birth = $row->birth_date !== null ? CarbonImmutable::parse(substr((string) $row->birth_date, 0, 10)) : null;
        $identification = $row->identification !== null ? (string) $row->identification : null;

        return [
            'caravan_id' => (int) $row->id,
            'label' => AnimalLabel::of($identification, $row->mother_identification !== null ? (string) $row->mother_identification : null, 'H'),
            'destination' => $row->subcategory_code === self::REPLACEMENT_SUBCATEGORY ? self::DESTINATION_REPLACEMENT : self::DESTINATION_UNDECLARED,
            'birth_date' => $birth?->toDateString(),
            'generation' => $birth !== null ? (int) $birth->year : null,
            'age_months' => $birth !== null ? (int) $birth->diffInMonths($today) : null,
            'teeth' => $row->teeth !== null ? (int) $row->teeth : null,
            // Born here when its birth is on record; bought when it came on an entry order or from a provider.
            'origin' => match (true) {
                $row->birth_date !== null => 'BORN',
                (int) $row->entry_lines > 0 || $row->provider_id !== null => 'PURCHASED',
                default => null,
            },
            'breed' => $ref($row->breed_id, $row->breed_name),
            'mother' => $animal($row->mother_id, $row->mother_identification),
            // Only the confirmed sire; a candidate is never the father.
            'sire' => $animal($row->sire_id, $row->sire_identification),
            'batch' => $ref($row->batch_id, $row->batch_name),
            'batch_type' => $row->batch_type_id !== null
                ? ['id' => (int) $row->batch_type_id, 'code' => $row->batch_type_code, 'name' => $row->batch_type_name]
                : null,
            'category_id' => (int) $row->category_id,
            'subcategory_id' => $row->subcategory_id !== null ? (int) $row->subcategory_id : null,
            'in_replacement_batch' => $row->batch_type_code === self::REPLACEMENT_BATCH_TYPE,
            'activity' => $ref($row->activity_id, $row->activity_name),
            'breeding_eligible' => (bool) $row->is_breeding_eligible,
            'breeding_exclusion_reason' => $row->breeding_exclusion_reason,
            'weight_kg' => $weight !== null ? (float) $weight->weight : null,
            'weight_date' => $weight !== null ? substr((string) $weight->weighing_date, 0, 10) : null,
            'weight_is_batch_average' => $weight !== null ? in_array($weight->type_code, self::BATCH_AVERAGE_TYPES, true) : null,
        ];
    }
}
