<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Queries;

use App\Core\Enums\CategoryChangeCause;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Primípara (a cow of her first calving), derived from what is recorded, never stored: her change
 * from heifer to cow by a calving is in her category history (CALVING, STILLBIRTH, or an abortion
 * declared as a calving) and no calving was recorded after it. A cow bought as an adult, whose
 * history is unknown here, is never one. The caller also requires the cow category today.
 *
 * Correlated on `caravans.id`; it selects 1 when she is one and null otherwise.
 */
final class PrimiparitySubquery
{
    private const STILLBORN = 'STILLBORN';

    public static function make(): Builder
    {
        return DB::table('caravan_category_changes as first_calving')
            ->whereColumn('first_calving.caravan_id', 'caravans.id')
            ->whereColumn('first_calving.from_category_id', '!=', 'first_calving.to_category_id')
            ->whereIn('first_calving.cause', array_map(
                static fn (CategoryChangeCause $cause): string => $cause->value,
                CategoryChangeCause::firstCalvingCauses()
            ))
            ->whereNotExists(static fn (Builder $later) => $later
                ->selectRaw('1')
                ->from('caravan_gestations as later')
                ->leftJoin('gestation_loss_reasons as later_loss', 'later_loss.id', '=', 'later.loss_reason_id')
                ->whereColumn('later.caravan_id', 'first_calving.caravan_id')
                // Day against day: a date may be stored with a time part (SQLite).
                ->whereRaw('DATE(later.end_date) > DATE(first_calving.occurred_on)')
                ->where(static fn (Builder $calved) => $calved
                    ->where('later.success', true)
                    ->orWhere('later_loss.code', self::STILLBORN)))
            ->selectRaw('1')
            ->limit(1);
    }
}
