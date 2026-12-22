<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\LineageEntity;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\ServiceExposureExitReason;
use App\Core\Enums\ServiceOrderMaleStatus;
use App\Core\Interfaces\IExitSaleReversalRepository;
use Illuminate\Support\Facades\DB;

/**
 * Query-builder access to what a sale wrote outside its order. The caravan ids come from the
 * order of the active company, already scoped by the caller.
 */
final class EloquentExitSaleReversalRepository implements IExitSaleReversalRepository
{
    /** What closeBySale writes on the pregnancy of a female that left pregnant. */
    private const SOLD_PREGNANT_NOTE = 'Vendida preñada';

    public function lastMovementIds(array $caravanIds): array
    {
        if ($caravanIds === []) {
            return [];
        }

        return DB::table('caravan_movements')
            ->whereIn('caravan_id', $caravanIds)
            ->groupBy('caravan_id')
            ->selectRaw('caravan_id, MAX(id) as last_id')
            ->pluck('last_id', 'caravan_id')
            ->mapWithKeys(fn ($id, $caravanId) => [(int) $caravanId => (int) $id])
            ->all();
    }

    public function pregnanciesClosedBySale(array $exitDates): array
    {
        $found = [];
        foreach ($exitDates as $caravanId => $date) {
            $id = DB::table('caravan_gestations')
                ->where('caravan_id', $caravanId)
                ->where('is_current', false)
                ->whereNull('success')
                ->where('notes', self::SOLD_PREGNANT_NOTE)
                ->whereDate('end_date', $date)
                ->orderByDesc('id')
                ->value('id');

            if ($id !== null) {
                $found[(int) $caravanId] = (int) $id;
            }
        }

        return $found;
    }

    public function reopenPregnancy(int $gestationId): void
    {
        DB::table('caravan_gestations')->where('id', $gestationId)->update([
            'is_current' => true,
            'end_date' => null,
            'notes' => null,
            'updated_at' => now(),
        ]);
    }

    public function nursingEndedBySale(array $exitDates): array
    {
        $found = [];
        foreach ($exitDates as $caravanId => $date) {
            $ended = DB::table('caravan_lineage')
                ->where('caravan_id', $caravanId)
                ->where('is_nursing', false)
                ->where('nursing_end_reason', LineageEntity::ENDED_EXITED)
                ->whereDate('nursing_ended_at', $date)
                ->exists();

            if ($ended) {
                $found[] = (int) $caravanId;
            }
        }

        return $found;
    }

    public function calvesWeanedBySale(array $motherExitDates): array
    {
        $found = [];
        foreach ($motherExitDates as $motherId => $date) {
            $calves = DB::table('caravan_lineage as l')
                ->where('l.mother_id', $motherId)
                ->where('l.is_nursing', false)
                ->where('l.nursing_end_reason', LineageEntity::ENDED_WEANED)
                ->whereNull('l.weaning_type')
                ->whereDate('l.nursing_ended_at', $date)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('caravan_deaths as d')->whereColumn('d.caravan_id', 'l.caravan_id'))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('exit_order_animals as x')->whereColumn('x.caravan_id', 'l.caravan_id')->where('x.status', 'EXITED'))
                ->pluck('l.caravan_id');

            foreach ($calves as $calfId) {
                $found[] = (int) $calfId;
            }
        }

        return array_values(array_unique($found));
    }

    public function restoreNursing(array $caravanIds): void
    {
        if ($caravanIds === []) {
            return;
        }

        DB::table('caravan_lineage')->whereIn('caravan_id', $caravanIds)->update([
            'is_nursing' => true,
            'nursing_ended_at' => null,
            'nursing_end_reason' => null,
            'weaning_type' => null,
            'updated_at' => now(),
        ]);
    }

    public function exposuresClosedBySale(array $exitDates): array
    {
        $rows = [];
        foreach ($exitDates as $caravanId => $date) {
            $found = DB::table('service_order_females as f')
                ->join('service_orders as o', 'o.id', '=', 'f.service_order_id')
                ->where('f.female_caravan_id', $caravanId)
                ->where('f.exit_reason', ServiceExposureExitReason::SALE->value)
                ->whereDate('f.exposed_until', $date)
                ->get(['f.id', 'f.female_caravan_id', 'o.id as order_id', 'o.code', 'o.status', 'o.actual_end_date']);

            foreach ($found as $row) {
                $rows[] = [
                    'id' => (int) $row->id,
                    'female_id' => (int) $row->female_caravan_id,
                    'order_id' => (int) $row->order_id,
                    'order_code' => (string) $row->code,
                    'order_status' => (string) $row->status,
                    'bulls_out_on' => $row->actual_end_date !== null ? substr((string) $row->actual_end_date, 0, 10) : null,
                ];
            }
        }

        return $rows;
    }

    public function restoreExposure(int $exposureId, ?string $until, ?string $exitReason): void
    {
        $row = DB::table('service_order_females')->where('id', $exposureId)->first(['reproductive_status']);
        if ($row === null) {
            return;
        }

        $update = ['exposed_until' => $until, 'exit_reason' => $exitReason, 'updated_at' => now()];
        // The sale marked her as gone before any verdict: she is waiting for it again.
        if ($row->reproductive_status === FemaleReproductiveVerdict::EXITED->value) {
            $update['reproductive_status'] = FemaleReproductiveVerdict::UNCHECKED->value;
        }

        DB::table('service_order_females')->where('id', $exposureId)->update($update);
    }

    public function removeWeighing(int $weightId, int $caravanId): void
    {
        $wasCurrent = (bool) DB::table('caravan_weights')->where('id', $weightId)->value('current');
        DB::table('caravan_weights')->where('id', $weightId)->where('caravan_id', $caravanId)->delete();

        if (!$wasCurrent) {
            return;
        }

        $latest = DB::table('caravan_weights')
            ->where('caravan_id', $caravanId)
            ->orderByDesc('weighing_date')
            ->orderByDesc('id')
            ->value('id');

        if ($latest !== null) {
            DB::table('caravan_weights')->where('id', $latest)->update(['current' => true]);
        }
    }

    public function clearExitWeight(array $caravanIds): void
    {
        if ($caravanIds === []) {
            return;
        }

        DB::table('caravans')->whereIn('id', $caravanIds)->update(['exit_weight' => null, 'updated_at' => now()]);
    }

    public function bullsSoldBy(array $caravanIds, string $saleCode): array
    {
        if ($caravanIds === []) {
            return [];
        }

        return DB::table('service_order_males as m')
            ->join('service_orders as o', 'o.id', '=', 'm.service_order_id')
            ->whereIn('m.male_caravan_id', $caravanIds)
            ->where('m.status', ServiceOrderMaleStatus::SOLD->value)
            ->where('m.exit_notes', "Venta {$saleCode}")
            ->get(['m.id', 'm.male_caravan_id', 'o.id as order_id', 'o.code', 'o.status'])
            ->map(static fn (object $row): array => [
                'row_id' => (int) $row->id,
                'caravan_id' => (int) $row->male_caravan_id,
                'order_id' => (int) $row->order_id,
                'order_code' => (string) $row->code,
                'order_status' => (string) $row->status,
            ])
            ->values()
            ->all();
    }

    public function restoreBull(int $rowId, bool $active): void
    {
        DB::table('service_order_males')->where('id', $rowId)->update($active
            ? ['status' => ServiceOrderMaleStatus::ACTIVE->value, 'retired_at' => null, 'exit_notes' => null, 'updated_at' => now()]
            : ['status' => ServiceOrderMaleStatus::COMPLETED->value, 'exit_notes' => null, 'updated_at' => now()]);
    }

    public function batchesStoppedBySale(array $batchDates): array
    {
        $found = [];
        foreach ($batchDates as $batchId => $date) {
            $rows = DB::table('service_order_batches as b')
                ->join('service_orders as o', 'o.id', '=', 'b.service_order_id')
                ->where('b.batch_id', $batchId)
                ->where('b.exit_reason', ServiceExposureExitReason::SALE->value)
                ->whereDate('b.served_until', $date)
                ->get(['b.id', 'o.id as order_id', 'o.code', 'o.status']);
            foreach ($rows as $row) {
                $found[] = [
                    'id' => (int) $row->id,
                    'order_id' => (int) $row->order_id,
                    'order_code' => (string) $row->code,
                    'order_status' => (string) $row->status,
                ];
            }
        }

        return $found;
    }

    public function reopenServedBatch(int $rowId): void
    {
        DB::table('service_order_batches')->where('id', $rowId)->update([
            'served_until' => null,
            'exit_reason' => null,
            'updated_at' => now(),
        ]);
    }
}
