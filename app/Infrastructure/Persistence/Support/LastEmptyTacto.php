<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Support;

use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\ServiceOrderStatus;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The females whose last tacto was empty and that did not go back to service (nor carried a
 * pregnancy) since. A female without a pregnancy that is not here was never diagnosed, or was
 * served again. Filter it by `f.female_caravan_id`; the current pregnancy is up to the caller.
 */
final class LastEmptyTacto
{
    public static function query(): Builder
    {
        return DB::table('service_order_females as f')
            ->join('service_orders as fo', 'fo.id', '=', 'f.service_order_id')
            ->where('fo.status', '!=', ServiceOrderStatus::CANCELLED->value)
            ->where('f.reproductive_status', FemaleReproductiveVerdict::EMPTY->value)
            ->whereNotNull('f.diagnosed_at')
            ->whereNotExists(static fn (Builder $later) => $later->selectRaw('1')
                ->from('service_order_females as l')
                ->join('service_orders as lo', 'lo.id', '=', 'l.service_order_id')
                ->whereColumn('l.female_caravan_id', 'f.female_caravan_id')
                ->whereColumn('l.id', '!=', 'f.id')
                ->where('lo.status', '!=', ServiceOrderStatus::CANCELLED->value)
                ->where(static fn (Builder $q) => $q
                    ->whereColumn('l.diagnosed_at', '>', 'f.diagnosed_at')
                    ->orWhereColumn('l.exposed_from', '>', 'f.diagnosed_at')))
            ->whereNotExists(static fn (Builder $ended) => $ended->selectRaw('1')
                ->from('caravan_gestations as eg')
                ->whereColumn('eg.caravan_id', 'f.female_caravan_id')
                ->whereColumn('eg.end_date', '>', 'f.diagnosed_at'));
    }

    /**
     * @param list<int> $femaleIds
     * @return array<int, array{date: string, order_id: int, order_code: string}>
     */
    public static function of(array $femaleIds): array
    {
        if ($femaleIds === []) {
            return [];
        }

        $found = [];
        foreach (self::query()->whereIn('f.female_caravan_id', $femaleIds)->orderBy('f.id')->get(['f.female_caravan_id', 'f.diagnosed_at', 'fo.id', 'fo.code']) as $row) {
            $found[(int) $row->female_caravan_id] = [
                'date' => substr((string) $row->diagnosed_at, 0, 10),
                'order_id' => (int) $row->id,
                'order_code' => (string) $row->code,
            ];
        }

        return $found;
    }
}
