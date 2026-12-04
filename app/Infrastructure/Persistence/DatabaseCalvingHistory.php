<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Interfaces\ICalvingHistory;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class DatabaseCalvingHistory implements ICalvingHistory
{
    private const STILLBORN_REASON = 'STILLBORN';

    public function lastCalvings(array $caravanIds): array
    {
        return $this->query($caravanIds, null, null);
    }

    public function calvingsBefore(array $caravanIds, string $onOrBefore, int $exceptServiceOrderId): array
    {
        return $this->query($caravanIds, $onOrBefore, $exceptServiceOrderId);
    }

    /**
     * @param int[] $caravanIds
     * @return array<int, array{identification: string, last_calving: string}>
     */
    private function query(array $caravanIds, ?string $onOrBefore, ?int $exceptServiceOrderId): array
    {
        if ($caravanIds === []) {
            return [];
        }

        return DB::table('caravan_gestations as g')
            ->join('caravans as c', 'c.id', '=', 'g.caravan_id')
            ->leftJoin('gestation_loss_reasons as loss', 'loss.id', '=', 'g.loss_reason_id')
            ->whereIn('g.caravan_id', array_values(array_unique(array_map('intval', $caravanIds))))
            ->whereNotNull('g.end_date')
            ->where(static fn (Builder $calved) => $calved
                ->where('g.success', true)
                ->orWhere('loss.code', self::STILLBORN_REASON))
            ->when($onOrBefore !== null, static fn (Builder $q) => $q->whereDate('g.end_date', '<=', $onOrBefore))
            ->when($exceptServiceOrderId !== null, static fn (Builder $q) => $q->where(static fn (Builder $other) => $other
                ->whereNull('g.service_order_id')
                ->orWhere('g.service_order_id', '!=', $exceptServiceOrderId)))
            ->groupBy('c.id', 'c.identification')
            ->selectRaw('c.id, c.identification, MAX(DATE(g.end_date)) as last_calving')
            ->get()
            ->mapWithKeys(static fn (object $row): array => [
                (int) $row->id => [
                    'identification' => (string) $row->identification,
                    'last_calving' => substr((string) $row->last_calving, 0, 10),
                ],
            ])
            ->all();
    }
}
