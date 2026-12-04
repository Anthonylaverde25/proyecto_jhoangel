<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\ValueObjects\AnimalLabel;
use App\Application\Mappers\WeaningOrderMapper;
use App\Core\Entities\WeaningOrderEntity;
use App\Core\Enums\TransferOrderStatus;
use App\Core\Enums\WeaningOrderAnimalStatus;
use App\Core\Interfaces\IWeaningOrderRepository;
use App\Models\WeaningOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class EloquentWeaningOrderRepository implements IWeaningOrderRepository
{
    private const DETAIL_RELATIONS = [
        'destinationActivity',
        'requestedByUser',
        'destinations.targetBatch',
        'destinations.resolvedBatch',
        'animals.sourceBatch',
        'animals.caravan.categoryRelation',
        'animals.caravan.subcategoryRelation',
        'animals.caravan.activeCastration',
        'animals.caravan.lineage.mother',
        'animals.targetCategory',
        'animals.targetSubcategory',
        'animals.deviations',
        'history.actionUser',
    ];

    public function save(WeaningOrderEntity $order, ?int $actionUserId, ?string $reason = null, ?array $metadata = null): WeaningOrderEntity
    {
        $id = DB::transaction(function () use ($order, $actionUserId, $reason, $metadata): int {
            $isNew = $order->getId() === null;
            $model = $isNew
                ? new WeaningOrder()
                : WeaningOrder::where('company_id', $order->getCompanyId())->findOrFail($order->getId());
            $oldStatus = $isNew ? null : $model->status;

            $model->fill([
                'company_id' => $order->getCompanyId(),
                'code' => $order->getCode(),
                'status' => $order->getStatus()->value,
                'kind' => $order->getKind()->value,
                'destination_mode' => $order->getDestinationMode(),
                'category_mode' => $order->getCategoryMode()->value,
                'destination_activity_id' => $order->getDestinationActivityId(),
                'weaning_type' => $order->getWeaningType()?->value,
                'planned_head_count' => $order->getPlannedHeadCount(),
                'weaning_date' => $order->getWeaningDate(),
                'requested_by_user_id' => $order->getRequestedByUserId(),
                'emitted_at' => $order->getEmittedAt(),
                'printed_at' => $order->getPrintedAt(),
                'first_executed_at' => $order->getFirstExecutedAt(),
                'closed_at' => $order->getClosedAt(),
                'responsable' => $order->getResponsable(),
                'observations' => $order->getObservations(),
                'closing_reason' => $order->getClosingReason(),
            ]);
            $model->save();

            // A draft that was rewritten gets its roster replaced whole: it committed nothing.
            $rewrite = $isNew || $order->isRosterReplaced();

            if (!$isNew && $rewrite) {
                $model->animals()->delete();
                $model->destinations()->delete();
            }

            $destinationIdByKey = $this->syncDestinations($model, $order, $rewrite);
            $this->syncAnimals($model, $order, $rewrite, $destinationIdByKey);

            if ($isNew || $oldStatus !== $model->status || $metadata !== null) {
                $model->history()->create([
                    'company_id' => $model->company_id,
                    'from_status' => $oldStatus,
                    'to_status' => $model->status,
                    'action_user_id' => $actionUserId,
                    'action_reason' => $reason,
                    'action_metadata' => $metadata,
                ]);
            }

            return (int) $model->id;
        });

        return $this->findById($id, $order->getCompanyId())
            ?? throw new \RuntimeException('The weaning order could not be read back after saving.');
    }

    public function findById(int $id, int $companyId): ?WeaningOrderEntity
    {
        $model = WeaningOrder::with(self::DETAIL_RELATIONS)
            ->where('company_id', $companyId)
            ->find($id);

        return $model !== null ? WeaningOrderMapper::toEntity($model) : null;
    }

    public function findByCode(string $code, int $companyId): ?WeaningOrderEntity
    {
        $model = WeaningOrder::with(self::DETAIL_RELATIONS)
            ->where('company_id', $companyId)
            ->where('code', strtoupper(trim($code)))
            ->first();

        return $model !== null ? WeaningOrderMapper::toEntity($model) : null;
    }

    public function list(int $companyId, ?string $status = null, ?string $kind = null): array
    {
        // The roll is loaded with its source batch but without the calves: the list needs how many
        // were weaned and from where, not who.
        return WeaningOrder::with([
            'destinationActivity',
            'requestedByUser',
            'destinations.targetBatch',
            'destinations.resolvedBatch',
            'animals.sourceBatch',
        ])
            ->where('company_id', $companyId)
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->orderByDesc('id')
            ->get()
            ->map(fn (WeaningOrder $model) => WeaningOrderMapper::toEntity($model))
            ->all();
    }

    public function lastCodeWithPrefix(string $prefix, int $companyId): ?string
    {
        $code = WeaningOrder::where('company_id', $companyId)
            ->where('code', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('code')
            ->value('code');

        return $code !== null ? (string) $code : null;
    }

    public function findPendingWeaningWeights(int $companyId, string $since, ?int $orderId = null): array
    {
        return DB::table('weaning_order_animals as l')
            ->join('weaning_orders as o', 'o.id', '=', 'l.weaning_order_id')
            ->join('caravan_movements as m', 'm.id', '=', 'l.caravan_movement_id')
            ->join('caravans as c', 'c.id', '=', 'l.caravan_id')
            ->leftJoin('batches as b', 'b.id', '=', 'c.batch_id')
            ->where('l.company_id', $companyId)
            ->where('l.status', 'WEANED')
            ->where('l.not_weighed', true)
            ->whereDate('m.movement_date', '>=', $since)
            ->when($orderId !== null, fn ($q) => $q->where('o.id', $orderId))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))
                ->from('caravan_weights as w')
                ->whereColumn('w.caravan_id', 'l.caravan_id')
                ->whereColumn('w.weighing_date', '>=', DB::raw('DATE(m.movement_date)')))
            ->orderBy('m.movement_date')
            ->orderBy('c.identification')
            ->get(['l.caravan_id', 'c.identification', 'c.sex', 'm.movement_date', 'o.id as order_id', 'o.code as order_code', 'c.batch_id', 'b.name as batch_name'])
            ->map(fn (object $row): array => [
                'caravan_id' => (int) $row->caravan_id,
                'identification' => (string) $row->identification,
                'sex' => $row->sex !== null ? (string) $row->sex : null,
                'weaned_on' => substr((string) $row->movement_date, 0, 10),
                'order_id' => (int) $row->order_id,
                'order_code' => (string) $row->order_code,
                'batch_id' => $row->batch_id !== null ? (int) $row->batch_id : null,
                'batch_name' => $row->batch_name !== null ? (string) $row->batch_name : null,
            ])
            ->values()
            ->all();
    }

    public function weanedCalves(int $companyId): array
    {
        // The last weaning movement of each calf: a calf is weaned once, but data may carry more.
        $lastWeaning = DB::table('caravan_movements')
            ->where('type', 'WEANING')
            ->where('company_id', $companyId)
            ->groupBy('caravan_id')
            ->select('caravan_id', DB::raw('MAX(id) as movement_id'));

        return DB::table('caravans')
            ->join('caravan_lineage', 'caravan_lineage.caravan_id', '=', 'caravans.id')
            ->leftJoin('batches', 'batches.id', '=', 'caravans.batch_id')
            ->leftJoinSub($lastWeaning, 'last_weaning', 'last_weaning.caravan_id', '=', 'caravans.id')
            ->leftJoin('caravan_movements', 'caravan_movements.id', '=', 'last_weaning.movement_id')
            ->leftJoin('weaning_order_animals', 'weaning_order_animals.caravan_movement_id', '=', 'caravan_movements.id')
            ->leftJoin('weaning_orders', 'weaning_orders.id', '=', 'weaning_order_animals.weaning_order_id')
            // A calf that died at foot is not nursing either, but it was never weaned.
            ->leftJoin('caravan_deaths', 'caravan_deaths.caravan_id', '=', 'caravans.id')
            ->whereNull('caravan_deaths.caravan_id')
            ->where('caravans.company_id', $companyId)
            ->whereNotNull('caravans.identification')
            ->where('caravan_lineage.is_nursing', false)
            ->get([
                'caravans.id',
                'caravans.identification',
                'batches.name as batch_name',
                'caravan_movements.movement_date',
                'weaning_orders.code as order_code',
            ])
            ->map(static fn ($row): array => [
                'caravan_id' => (int) $row->id,
                'identification' => (string) $row->identification,
                'batch_name' => $row->batch_name !== null ? (string) $row->batch_name : null,
                'weaned_on' => $row->movement_date !== null ? substr((string) $row->movement_date, 0, 10) : null,
                'order_code' => $row->order_code !== null ? (string) $row->order_code : null,
            ])
            ->values()
            ->all();
    }

    public function findCommittedCaravans(array $caravanIds, int $companyId): array
    {
        if ($caravanIds === []) {
            return [];
        }

        return DB::table('weaning_order_animals')
            ->join('weaning_orders', 'weaning_order_animals.weaning_order_id', '=', 'weaning_orders.id')
            ->where('weaning_orders.company_id', $companyId)
            ->whereIn('weaning_orders.status', [TransferOrderStatus::ISSUED->value, TransferOrderStatus::PARTIAL->value])
            ->where('weaning_order_animals.status', WeaningOrderAnimalStatus::PENDING->value)
            ->whereIn('weaning_order_animals.caravan_id', $caravanIds)
            ->pluck('weaning_orders.code', 'weaning_order_animals.caravan_id')
            ->mapWithKeys(fn ($code, $caravanId) => [(int) $caravanId => (string) $code])
            ->all();
    }

    public function calfFacts(array $caravanIds, int $companyId): array
    {
        if ($caravanIds === []) {
            return [];
        }

        $facts = [];

        DB::table('caravans')
            ->leftJoin('caravan_lineage', 'caravan_lineage.caravan_id', '=', 'caravans.id')
            ->leftJoin('caravans as mothers', 'mothers.id', '=', 'caravan_lineage.mother_id')
            ->leftJoin('caravan_deaths', 'caravan_deaths.caravan_id', '=', 'caravans.id')
            ->where('caravans.company_id', $companyId)
            ->whereIn('caravans.id', $caravanIds)
            ->get([
                'caravans.id',
                'caravans.identification',
                'mothers.identification as mother_identification',
                'caravan_deaths.death_date',
                'caravans.batch_id',
                'caravans.sex',
                'caravans.category_id',
                'caravans.subcategory_id',
                'caravan_lineage.is_nursing',
                'caravan_lineage.birth_date',
                // An active (not voided) castration: a castrated calf weans into novillito.
                DB::raw('EXISTS (SELECT 1 FROM caravan_castrations cc WHERE cc.caravan_id = caravans.id AND cc.voided_at IS NULL) as is_castrated'),
            ])
            ->each(function ($row) use (&$facts): void {
                $facts[(int) $row->id] = [
                    'identification' => $row->identification !== null ? (string) $row->identification : null,
                    'label' => AnimalLabel::of($row->identification, $row->mother_identification, (string) $row->sex),
                    'death_date' => $row->death_date !== null ? substr((string) $row->death_date, 0, 10) : null,
                    'batch_id' => $row->batch_id !== null ? (int) $row->batch_id : null,
                    'sex' => (string) $row->sex,
                    'is_nursing' => $row->is_nursing !== null ? (bool) $row->is_nursing : null,
                    'birth_date' => $row->birth_date !== null ? substr((string) $row->birth_date, 0, 10) : null,
                    'is_castrated' => (bool) $row->is_castrated,
                    'category_id' => $row->category_id !== null ? (int) $row->category_id : null,
                    'subcategory_id' => $row->subcategory_id !== null ? (int) $row->subcategory_id : null,
                ];
            });

        return $facts;
    }

    /**
     * Destinations are written whole once; afterwards only the batch each one resolved to changes.
     *
     * @return array<string, int> destination key => row id
     */
    private function syncDestinations(WeaningOrder $model, WeaningOrderEntity $order, bool $isNew): array
    {
        $idByKey = [];

        if ($isNew) {
            foreach ($order->getDestinations() as $destination) {
                $row = $model->destinations()->create([
                    'company_id' => $model->company_id,
                    'destination_key' => $destination->getKey(),
                    'label' => $destination->getLabel(),
                    'target_batch_id' => $destination->getTargetBatchId(),
                    'new_batch_name' => $destination->getNewBatchName(),
                    'is_confined' => $destination->isConfined(),
                    'stays_in_place' => $destination->staysInPlace(),
                    'resolved_batch_id' => $destination->getResolvedBatchId(),
                ]);

                $idByKey[$destination->getKey()] = (int) $row->id;
            }

            return $idByKey;
        }

        foreach ($order->getDestinations() as $destination) {
            // A destination declared when the calves were weaned, which the plan did not have.
            if ($destination->getId() === null) {
                $row = $model->destinations()->create([
                    'company_id' => $model->company_id,
                    'destination_key' => $destination->getKey(),
                    'label' => $destination->getLabel(),
                    'target_batch_id' => $destination->getTargetBatchId(),
                    'new_batch_name' => $destination->getNewBatchName(),
                    'is_confined' => $destination->isConfined(),
                    'stays_in_place' => $destination->staysInPlace(),
                    'resolved_batch_id' => $destination->getResolvedBatchId(),
                ]);
                $idByKey[$destination->getKey()] = (int) $row->id;
                continue;
            }

            $idByKey[$destination->getKey()] = $destination->getId();

            if ($destination->getResolvedBatchId() !== null) {
                $model->destinations()
                    ->whereKey($destination->getId())
                    ->whereNull('resolved_batch_id')
                    ->update(['resolved_batch_id' => $destination->getResolvedBatchId()]);
            }
        }

        return $idByKey;
    }

    /**
     * @param array<string, int> $destinationIdByKey
     */
    private function syncAnimals(WeaningOrder $model, WeaningOrderEntity $order, bool $isNew, array $destinationIdByKey): void
    {
        if ($isNew) {
            $now = now();
            $rows = [];

            foreach ($order->getAnimals() as $animal) {
                $rows[] = [
                    'company_id' => $model->company_id,
                    'weaning_order_id' => $model->id,
                    'caravan_id' => $animal->getCaravanId(),
                    'source_batch_id' => $animal->getSourceBatchId(),
                    'weaning_order_destination_id' => $animal->getDestinationKey() !== null
                        ? ($destinationIdByKey[$animal->getDestinationKey()] ?? null)
                        : null,
                    // The plan, written once with the roll and never again.
                    'planned_destination_id' => $animal->getPlannedDestinationKey() !== null
                        ? ($destinationIdByKey[$animal->getPlannedDestinationKey()] ?? null)
                        : null,
                    'target_category_id' => $animal->getTargetCategoryId(),
                    'target_subcategory_id' => $animal->getTargetSubcategoryId(),
                    'status' => $animal->getStatus()->value,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('weaning_order_animals')->insert($chunk);
            }

            return;
        }

        $current = $model->animals()->get()->keyBy('caravan_id');

        foreach ($order->getAnimals() as $animal) {
            $row = $current->get($animal->getCaravanId());

            if ($row === null) {
                continue;
            }

            // A line pointed to another destination when its calf was weaned.
            $destinationId = $animal->getDestinationKey() !== null ? ($destinationIdByKey[$animal->getDestinationKey()] ?? null) : null;

            if ($order->areDestinationsRedeclared() && $destinationId !== null && (int) $row->weaning_order_destination_id !== $destinationId) {
                $row->update(['weaning_order_destination_id' => $destinationId]);
            }

            if ($row->status === $animal->getStatus()->value) {
                continue;
            }

            $row->update([
                'status' => $animal->getStatus()->value,
                'weaned_at' => $animal->getWeanedAt(),
                'caravan_movement_id' => $animal->getCaravanMovementId(),
                'not_weighed' => $animal->isNotWeighed(),
                // The C/S decided at the chute, when the order left it for then.
                'target_category_id' => $animal->getTargetCategoryId(),
                'target_subcategory_id' => $animal->getTargetSubcategoryId(),
            ]);
        }
    }
}
