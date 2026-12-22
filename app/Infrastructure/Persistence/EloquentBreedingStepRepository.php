<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\BreedingStepMapper;
use App\Core\Entities\BreedingStepEntity;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\ServiceExposureExitReason;
use App\Core\Enums\SaleVoidMovement;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Enums\TransferVoidMovement;
use App\Core\Interfaces\IBreedingStepRepository;
use App\Core\ValueObjects\BreedingStepAnimal;
use App\Models\BreedingStep;
use App\Models\CaravanGestation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class EloquentBreedingStepRepository implements IBreedingStepRepository
{
    public function save(BreedingStepEntity $step): BreedingStepEntity
    {
        return DB::transaction(function () use ($step): BreedingStepEntity {
            $model = BreedingStep::create(BreedingStepMapper::toAttributes($step));
            $model->animals()->createMany(array_map(
                static fn (BreedingStepAnimal $a): array => BreedingStepMapper::animalAttributes($a, $step->getCompanyId()),
                $step->getAnimals()
            ));

            return BreedingStepMapper::toEntity($model->load('animals'));
        });
    }

    public function findById(int $id, int $companyId): ?BreedingStepEntity
    {
        $model = BreedingStep::withoutGlobalScopes()->with(['animals' => static fn ($q) => $q->withoutGlobalScopes()])
            ->where('company_id', $companyId)
            ->find($id);

        return $model !== null ? BreedingStepMapper::toEntity($model) : null;
    }

    public function markVoided(BreedingStepEntity $step): void
    {
        BreedingStep::withoutGlobalScopes()
            ->where('company_id', $step->getCompanyId())
            ->whereKey($step->getId())
            ->update([
                'voided_at' => $step->getVoidedAt(),
                'voided_by_user_id' => $step->getVoidedByUserId(),
                'void_reason' => $step->getVoidReason(),
            ]);
    }

    public function decidablePregnant(array $batchIds, int $companyId, ?int $closingOrderId = null): array
    {
        if ($batchIds === []) {
            return [];
        }

        return DB::table('caravan_gestations as g')
            ->join('caravans as c', 'c.id', '=', 'g.caravan_id')
            ->leftJoin('service_orders as o', 'o.id', '=', 'g.service_order_id')
            ->where('g.is_current', true)
            ->where('c.company_id', $companyId)
            ->whereIn('c.batch_id', $batchIds)
            ->where(static function ($q) use ($closingOrderId): void {
                $q->whereNull('o.id')->orWhereNotIn('o.status', [ServiceOrderStatus::APPROVED->value, ServiceOrderStatus::BULLS_WITHDRAWN->value, ServiceOrderStatus::SERVICE_ENDED->value]);
                if ($closingOrderId !== null) {
                    // Hers by the tacto of this order, even when the pregnancy is of the one before.
                    $q->orWhere('o.id', $closingOrderId)->orWhereExists(static fn ($own) => $own->selectRaw('1')
                        ->from('service_order_females as f')
                        ->whereColumn('f.female_caravan_id', 'c.id')
                        ->where('f.service_order_id', $closingOrderId));
                }
            })
            ->distinct()
            ->pluck('c.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function growingBatches(int $companyId, ?int $batchId = null): array
    {
        return DB::table('batches as b')
            ->join('activities as a', 'a.id', '=', 'b.activity_id')
            ->where('b.company_id', $companyId)
            ->where('a.code', 'RECRIA')
            ->where('b.is_active', true)
            ->where('b.is_system', false)
            ->whereNull('b.farm_id')
            ->when($batchId !== null, static fn ($q) => $q->where('b.id', $batchId))
            ->orderBy('b.name')
            ->pluck('b.name', 'b.id')
            ->all();
    }

    public function calvedIn(array $batchIds, int $companyId): array
    {
        if ($batchIds === []) {
            return [];
        }

        return DB::table('caravan_lineage as l')
            ->join('caravans as m', 'm.id', '=', 'l.mother_id')
            ->join('caravans as calf', 'calf.id', '=', 'l.caravan_id')
            ->where('l.is_nursing', true)
            ->where('m.company_id', $companyId)
            ->whereIn('m.batch_id', $batchIds)
            ->whereColumn('calf.batch_id', 'm.batch_id')
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('caravan_gestations as g')
                ->whereColumn('g.caravan_id', 'm.id')->where('g.is_current', true))
            ->distinct()
            ->pluck('m.id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function batchOf(array $caravanIds, int $companyId): array
    {
        return DB::table('caravans')->where('company_id', $companyId)->whereIn('id', $caravanIds)
            ->pluck('batch_id', 'id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function factsBeforePassing(array $caravanIds, int $companyId): array
    {
        $facts = [];
        $keep = static function (iterable $days, string $fact) use (&$facts): void {
            foreach ($days as $id => $day) {
                if ($day !== null) {
                    $facts[(int) $id][$fact] = substr((string) $day, 0, 10);
                }
            }
        };
        $own = static fn () => DB::table('caravans as c')->where('c.company_id', $companyId)->whereIn('c.id', $caravanIds);

        // The day she entered is the one of the movement; `batch_assigned_at` is when it was loaded,
        // used only for the ones that never moved.
        $into = static fn () => $own()->join('caravan_movements as m', static fn ($j) => $j->on('m.caravan_id', '=', 'c.id')->on('m.to_batch_id', '=', 'c.batch_id'));
        $keep($own()->whereNotIn('c.id', $into()->select('c.id'))->pluck('c.batch_assigned_at', 'c.id'), 'entered');
        $keep($into()->whereNotIn('m.type', [SaleVoidMovement::TYPE, TransferVoidMovement::TYPE])
            ->groupBy('c.id')->selectRaw('c.id, MAX(m.movement_date) as day')->pluck('day', 'id'), 'entered');
        $keep($own()->join('caravan_gestations as g', static fn ($j) => $j->on('g.caravan_id', '=', 'c.id')->where('g.is_current', true))
            ->join('service_order_females as f', 'f.gestation_id', '=', 'g.id')
            ->groupBy('c.id')->selectRaw('c.id, MAX(f.diagnosed_at) as day')->pluck('day', 'id'), 'diagnosed');
        $keep($own()->join('caravan_lineage as l', static fn ($j) => $j->on('l.mother_id', '=', 'c.id')->where('l.is_nursing', true))
            ->groupBy('c.id')->selectRaw('c.id, MAX(l.birth_date) as day')->pluck('day', 'id'), 'calved');

        return $facts;
    }

    public function animalsIn(int $batchId, int $companyId): array
    {
        return DB::table('caravans')->where('company_id', $companyId)->where('batch_id', $batchId)
            ->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    }

    public function calvedSince(array $caravanIds, string $date, int $companyId): array
    {
        return DB::table('caravan_gestations as g')
            ->join('caravans as c', 'c.id', '=', 'g.caravan_id')
            ->where('c.company_id', $companyId)
            ->whereIn('g.caravan_id', $caravanIds)
            ->where('g.is_current', false)
            // A loss is not a calving.
            ->whereNull('g.loss_reason_id')
            ->whereDate('g.end_date', '>=', $date)
            ->distinct()
            ->pluck('g.caravan_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function undoExposures(array $caravanIds, int $sourceBatchId, int $targetBatchId, string $date): void
    {
        $serving = DB::table('service_orders')->select('id')->where('status', ServiceOrderStatus::APPROVED->value);
        $rows = static fn (int $batchId) => DB::table('service_order_females')
            ->whereIn('female_caravan_id', $caravanIds)
            ->where('exposed_batch_id', $batchId)
            ->whereIn('service_order_id', $serving);

        $rows($targetBatchId)->whereDate('exposed_from', $date)->where('joined_after_start', true)
            ->where('reproductive_status', FemaleReproductiveVerdict::UNCHECKED->value)
            ->delete();
        $rows($sourceBatchId)->whereDate('exposed_until', $date)->where('exit_reason', ServiceExposureExitReason::TRANSFERRED_OUT->value)
            ->update(['exposed_until' => null, 'exit_reason' => null, 'updated_at' => now()]);
    }

    public function standing(int $companyId, ?int $targetBatchId, ?int $serviceOrderId): array
    {
        return DB::table('breeding_steps as s')
            ->join('batches as sb', 'sb.id', '=', 's.source_batch_id')
            ->join('batches as tb', 'tb.id', '=', 's.target_batch_id')
            ->where('s.company_id', $companyId)
            ->whereNull('s.voided_at')
            ->when($targetBatchId !== null, static fn ($q) => $q->where('s.target_batch_id', $targetBatchId))
            ->when($serviceOrderId !== null, static fn ($q) => $q->where('s.service_order_id', $serviceOrderId))
            ->orderByDesc('s.stepped_on')->orderByDesc('s.id')
            ->get(['s.id', 's.kind', 's.stepped_on', 'sb.name as source', 'tb.name as target',
                DB::raw('(SELECT COUNT(*) FROM breeding_step_animals a WHERE a.breeding_step_id = s.id) as animals')])
            ->map(static fn (object $row): array => [
                'id' => (int) $row->id,
                'kind' => (string) $row->kind,
                'stepped_on' => substr((string) $row->stepped_on, 0, 10),
                'animals' => (int) $row->animals,
                'source_batch_name' => (string) $row->source,
                'target_batch_name' => (string) $row->target,
            ])
            ->all();
    }

    public function lastMovementId(int $companyId): ?int
    {
        $id = DB::table('caravan_movements')->where('company_id', $companyId)->max('id');

        return $id !== null ? (int) $id : null;
    }

    public function keepForSale(array $caravanIds, int $companyId, ?int $userId): int
    {
        return $this->currentPregnancies($caravanIds, $companyId)
            ->update(['kept_for_sale_at' => now(), 'kept_for_sale_by_user_id' => $userId]);
    }

    public function clearKeptForSale(array $caravanIds, int $companyId): void
    {
        $this->currentPregnancies($caravanIds, $companyId)
            ->update(['kept_for_sale_at' => null, 'kept_for_sale_by_user_id' => null]);
    }

    public function keptForSaleAmong(array $caravanIds, int $companyId): array
    {
        return $this->currentPregnancies($caravanIds, $companyId)
            ->whereNotNull('kept_for_sale_at')
            ->pluck('caravan_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function maleOnlyAmong(array $batchIds): array
    {
        return DB::table('caravans')->whereIn('batch_id', $batchIds)
            ->groupBy('batch_id')
            ->havingRaw("SUM(CASE WHEN sex = 'M' THEN 0 ELSE 1 END) = 0")
            ->pluck('batch_id')->map(static fn ($id): int => (int) $id)->all();
    }

    /** @param list<int> $caravanIds */
    private function currentPregnancies(array $caravanIds, int $companyId): Builder
    {
        return CaravanGestation::query()
            ->whereIn('caravan_id', $caravanIds)
            ->where('is_current', true)
            ->whereIn('caravan_id', DB::table('caravans')->select('id')->where('company_id', $companyId));
    }
}
