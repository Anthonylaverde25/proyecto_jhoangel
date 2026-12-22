<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Support;

use App\Core\Enums\BreedingStepKind;
use App\Core\Enums\CategoryChangeSource;
use App\Core\ValueObjects\ActivityMovementCriteria;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «Cambio de etapa»: the animals of a batch that became Cría as a whole, one row each with the same
 * columns as a movement, so «how many went from Recría to Cría» adds them without a transfer that
 * never happened. The batch is the same on both sides.
 */
final class StageChangeRows
{
    /** @return Collection<int, object> */
    public static function for(ActivityMovementCriteria $criteria): Collection
    {
        $day = 'DATE(s.stepped_on)';

        return DB::table('breeding_step_animals as sa')
            ->join('breeding_steps as s', 's.id', '=', 'sa.breeding_step_id')
            ->join('caravans as c', 'c.id', '=', 'sa.caravan_id')
            ->join('batches as b', 'b.id', '=', 's.source_batch_id')
            ->join('activities as fa', 'fa.id', '=', 's.from_activity_id')
            ->join('activities as ta', 'ta.id', '=', 's.to_activity_id')
            ->leftJoin('caravan_lineage as lin', 'lin.caravan_id', '=', 'c.id')
            ->leftJoin('caravans as mo', 'mo.id', '=', 'lin.mother_id')
            ->leftJoin('service_orders as so', 'so.id', '=', 's.service_order_id')
            ->where('s.company_id', $criteria->companyId)
            ->where('s.kind', BreedingStepKind::WHOLE_BATCH->value)
            ->whereNull('s.voided_at')
            ->when($criteria->from !== null, fn (Builder $q) => $q->whereRaw("{$day} >= ?", [$criteria->from]))
            ->when($criteria->to !== null, fn (Builder $q) => $q->whereRaw("{$day} <= ?", [$criteria->to]))
            ->when($criteria->fromActivityId !== null, fn (Builder $q) => $q->where('s.from_activity_id', $criteria->fromActivityId))
            ->when($criteria->toActivityId !== null, fn (Builder $q) => $q->where('s.to_activity_id', $criteria->toActivityId))
            ->when($criteria->batchId !== null, fn (Builder $q) => $q->where('s.source_batch_id', $criteria->batchId))
            ->when($criteria->sex !== null, fn (Builder $q) => $q->where('c.sex', $criteria->sex))
            ->when($criteria->caravanId !== null, fn (Builder $q) => $q->where('sa.caravan_id', $criteria->caravanId))
            ->when($criteria->orderCode !== null, fn (Builder $q) => $q->where('so.code', $criteria->orderCode))
            ->orderByDesc('sa.id')
            ->select([
                'sa.id', DB::raw("'" . ActivityMovementCriteria::KIND_STAGE_CHANGE . "' as type"), 's.stepped_on as movement_date',
                'sa.caravan_id', DB::raw('NULL as observations'),
                'c.identification', 'c.sex', 'mo.identification as mother_identification',
                'b.id as from_batch_id', 'b.name as from_batch_name', 'fa.id as from_activity_id', 'fa.name as from_activity_name',
                'b.id as to_batch_id', 'b.name as to_batch_name', 'ta.id as to_activity_id', 'ta.name as to_activity_name',
                'so.id as service_order_id', 'so.code as service_order_code',
                DB::raw('NULL as transfer_order_id'), DB::raw('NULL as weaning_order_id'),
                DB::raw('NULL as transfer_target_category_id'), DB::raw('NULL as transfer_category_mode'),
            ])
            // The step that made her «Reposición» left its change in the category history.
            ->selectSub(fn (Builder $sub) => $sub->from('caravan_category_changes as cc')
                ->select('cc.id')
                ->whereColumn('cc.caravan_id', 'sa.caravan_id')
                ->where('sa.became_replacement', true)
                ->whereRaw("DATE(cc.occurred_on) = {$day}")
                ->whereIn('cc.source_type', [CategoryChangeSource::SERVICE_ORDER->value, CategoryChangeSource::MANUAL->value])
                ->orderByDesc('cc.id')
                ->limit(1), 'linked_change_id')
            ->selectSub(self::nextChange('sa.caravan_id', $day), 'next_change_id')
            ->selectSub(self::weightAt('sa.caravan_id', $day), 'weight_id')
            ->get();
    }

    /** The first category change after the day: the category it had until then is its "from". */
    public static function nextChange(string $caravanColumn, string $day): \Closure
    {
        return static fn (Builder $sub) => $sub->from('caravan_category_changes as nc')
            ->select('nc.id')
            ->whereColumn('nc.caravan_id', $caravanColumn)
            ->whereRaw("DATE(nc.occurred_on) > {$day}")
            ->orderBy('nc.occurred_on')->orderBy('nc.id')
            ->limit(1);
    }

    /** The weight of the day, or the last one known before it. */
    public static function weightAt(string $caravanColumn, string $day): \Closure
    {
        return static fn (Builder $sub) => $sub->from('caravan_weights as w')
            ->select('w.id')
            ->whereColumn('w.caravan_id', $caravanColumn)
            ->whereRaw("DATE(w.weighing_date) <= {$day}")
            ->orderByDesc('w.weighing_date')->orderByDesc('w.id')
            ->limit(1);
    }
}
