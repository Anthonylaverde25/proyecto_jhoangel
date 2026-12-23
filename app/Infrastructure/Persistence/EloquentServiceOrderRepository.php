<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\ServiceOrderMapper;
use App\Core\Entities\ServiceOrderEntity;
use App\Core\Enums\BullReplacementReason;
use App\Core\Enums\FemaleReproductiveVerdict;
use App\Core\Enums\NotDiagnosedReason;
use App\Core\Enums\ReproductiveAptitudeStatus;
use App\Core\Enums\ServiceEntryKind;
use App\Core\Enums\ServiceExposureExitReason;
use App\Core\Enums\ServiceOrderKind;
use App\Core\Enums\ServiceOrderMaleStatus;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Interfaces\IServiceOrderRepository;
use App\Core\ValueObjects\OtherServiceExposure;
use App\Models\Batch;
use App\Models\Caravan;
use App\Models\CaravanMovement;
use App\Models\ServiceOrder;
use App\Models\ServiceOrderDiagnosisRound;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderFemale;
use App\Models\ServiceOrderLocation;
use App\Models\ServiceOrderFemaleDiagnosis;
use App\Models\ServiceOrderHistory;
use App\Models\ServiceOrderMale;
use Illuminate\Support\Facades\DB;

class EloquentServiceOrderRepository implements IServiceOrderRepository
{
    private const RELATIONS = [
        'servedBatches.batch:id,name',
        'assignee',
        'completedByEmployee',
        'notifiedEmployee',
        'males',
        'females',
        'lastInseminations',
        'history.actionUser',
        'serviceOrderMales',
        'bullReplacements.retiredMaleCaravan.currentWeight',
        'bullReplacements.replacementMaleCaravan.currentWeight',
        'bullReplacements.replacementMaleCaravan.bullHealthEvaluation',
        'bullReplacements.destinationBatch',
        'bullReplacements.user',
    ];

    public function save(ServiceOrderEntity $entity, int $actionUserId, ?string $reason = null, ?array $metadata = null): ServiceOrderEntity
    {
        return DB::transaction(function () use ($entity, $actionUserId, $reason, $metadata) {
            $isNew = $entity->getId() === null;
            $oldStatus = null;

            if (!$isNew) {
                $model = ServiceOrder::find($entity->getId());
                if ($model !== null) {
                    $oldStatus = $model->status;
                }
            } else {
                $model = new ServiceOrder();
            }

            $model = ServiceOrderMapper::toModel($entity, $model);
            $model->save();
            // A new order is planned on its batch until it starts (P17).
            if ($isNew) {
                foreach ($entity->getServedBatches() as $served) {
                    $this->writeServedBatch($model, (int) $served['batch_id'], null, null);
                }
            }

            // Sync pivote tables with company_id
            $malePivotData = [];
            if ($entity->getMaleDetails() !== []) {
                foreach ($entity->getMaleDetails() as $d) {
                    $malePivotData[(int)$d['male_caravan_id']] = [
                        'company_id'                     => $model->company_id,
                        'status'                         => $d['status'] ?? 'ACTIVE',
                        'retired_at'                     => $d['retired_at'] ?? null,
                        'snapshot_scrotal_circumference' => $d['scrotal_circumference'] ?? null,
                        'service_capacity'               => $d['service_capacity'] ?? null,
                    ];
                }
            } else {
                foreach ($entity->getAllMaleCaravanIds() as $maleId) {
                    $malePivotData[$maleId] = [
                        'company_id' => $model->company_id,
                        'status'     => 'ACTIVE',
                    ];
                }
            }
            $model->males()->sync($malePivotData);

            $femalePivotData = [];
            foreach ($entity->getFemaleCaravanIds() as $femaleId) {
                $pivotData = ['company_id' => $model->company_id];

                if ($entity->isControlledService()) {
                    foreach ($entity->getFemaleSireAssignments() as $assignment) {
                        if ((int)$assignment['female_caravan_id'] === (int)$femaleId) {
                            $pivotData['assigned_male_caravan_id'] = (int)$assignment['assigned_male_caravan_id'];
                            break;
                        }
                    }
                }

                $femalePivotData[$femaleId] = $pivotData;
            }
            $model->females()->sync($femalePivotData);

            // Check if status changed, it is a new record, or explicit audit metadata was supplied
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

            $this->syncExposureWithStatus($model);

            // Load relations to build the entity correctly
            $model->load(self::RELATIONS);

            return ServiceOrderMapper::toEntity($model);
        });
    }

    /**
     * Exposure follows the order lifecycle: an approved order exposes the females that were
     * still pending (planned DRAFT orders), and a closed order ends every open exposure.
     */
    private function syncExposureWithStatus(ServiceOrder $model): void
    {
        if ($model->status === ServiceOrderStatus::APPROVED->value) {
            $startDate = $model->actual_start_date?->format('Y-m-d') ?? now()->format('Y-m-d');
            ServiceOrderFemale::withoutGlobalScopes()
                ->where('service_order_id', $model->id)
                ->whereNull('exposed_from')
                ->update(['exposed_from' => $startDate]);
            // The bulls of a planned order join the females when it is approved.
            ServiceOrderMale::withoutGlobalScopes()
                ->where('service_order_id', $model->id)
                ->whereNull('joined_at')
                ->update(['joined_at' => $startDate]);

            return;
        }

        // An AI service ended from the menu closes its exposures like a closed order (repaso bulls
        // withdrawn already closed theirs).
        if (in_array($model->status, [ServiceOrderStatus::SUCCESS->value, ServiceOrderStatus::CANCELLED->value, ServiceOrderStatus::SERVICE_ENDED->value], true)) {
            $endDate = $model->actual_end_date?->format('Y-m-d') ?? now()->format('Y-m-d');
            $this->closeOpenExposures((int) $model->id, $endDate, ServiceExposureExitReason::SERVICE_CLOSED);
        }
    }

    public function findById(int $id, int $companyId): ?ServiceOrderEntity
    {
        $model = ServiceOrder::with(self::RELATIONS)
            ->where('id', $id)
            ->where('company_id', $companyId)
            ->first();
        if ($model === null) {
            return null;
        }

        $entity = ServiceOrderMapper::toEntity($model);
        $places = new EloquentServiceOrderPlaceRepository();
        $entity->withJoinedBullStays($places->joinedBullStaysOf($id, $companyId));
        $entity->withBullsLeftAlone($places->bullsLeftAloneIn($id, $companyId));

        return $entity;
    }

    public function findActiveOrdersByCaravans(array $caravanIds, int $companyId): array
    {
        if (empty($caravanIds)) {
            return [];
        }

        $activeStatuses = [
            ServiceOrderStatus::DRAFT->value,
            ServiceOrderStatus::APPROVED->value,
        ];

        // Search caravans assigned as ACTIVE males in active service orders
        $maleConflicts = DB::table('service_order_males')
            ->join('service_orders', 'service_order_males.service_order_id', '=', 'service_orders.id')
            ->where('service_orders.company_id', $companyId)
            ->whereIn('service_orders.status', $activeStatuses)
            ->where('service_order_males.status', 'ACTIVE')
            ->whereIn('service_order_males.male_caravan_id', $caravanIds)
            ->pluck('service_order_males.male_caravan_id')
            ->toArray();

        // Search caravans assigned as females in active service orders
        $femaleConflicts = DB::table('service_order_females')
            ->join('service_orders', 'service_order_females.service_order_id', '=', 'service_orders.id')
            ->where('service_orders.company_id', $companyId)
            ->whereIn('service_orders.status', $activeStatuses)
            ->whereIn('service_order_females.female_caravan_id', $caravanIds)
            ->whereNull('service_order_females.exposed_until')
            ->pluck('service_order_females.female_caravan_id')
            ->toArray();

        return array_unique(array_merge($maleConflicts, $femaleConflicts));
    }

    public function findBullOrigins(int $serviceOrderId, array $bullIds, int $companyId): array
    {
        $rows = DB::table('caravans as c')
            ->join('batches as b', 'b.id', '=', 'c.batch_id')
            ->join('service_order_males as m', function ($join) use ($serviceOrderId) {
                $join->on('m.male_caravan_id', '=', 'c.id')->where('m.service_order_id', $serviceOrderId);
            })
            ->where('c.company_id', $companyId)
            ->whereIn('c.id', array_values(array_unique($bullIds)))
            ->orderByDesc('m.id')
            ->get(['c.id', 'b.id as batch_id', 'b.name', 'm.joined_at']);

        $origins = [];
        foreach ($rows as $row) {
            $origins[(int) $row->id] ??= [
                'batch_id'   => (int) $row->batch_id,
                'batch_name' => (string) $row->name,
                'moved_on'   => substr((string) $row->joined_at, 0, 10),
            ];
        }

        return $origins;
    }

    public function findBullsInActiveOrders(int $companyId): array
    {
        $alone = [];

        return DB::table('service_order_males')
            ->join('service_orders', 'service_order_males.service_order_id', '=', 'service_orders.id')
            ->join('caravans', 'service_order_males.male_caravan_id', '=', 'caravans.id')
            // Where the service is today (P18), to mark the bull in its Torada (P19).
            ->leftJoin('service_order_locations as sol', static function ($join): void {
                $join->on('sol.service_order_id', '=', 'service_orders.id')->whereNull('sol.left_on');
            })
            ->leftJoin('paddocks', 'paddocks.id', '=', 'sol.paddock_id')
            ->where('service_orders.company_id', $companyId)
            ->whereIn('service_orders.status', [ServiceOrderStatus::DRAFT->value, ServiceOrderStatus::APPROVED->value])
            ->where('service_order_males.status', 'ACTIVE')
            ->orderBy('service_orders.id')
            ->get([
                'service_order_males.male_caravan_id', 'caravans.identification', 'service_orders.id', 'service_orders.code',
                'service_order_males.joined_at', 'sol.id as location_id', 'paddocks.name as paddock_name', 'caravans.batch_id',
            ])
            ->unique('male_caravan_id')
            ->map(fn ($row): array => [
                'caravan_id'     => (int) $row->male_caravan_id,
                'identification' => (string) $row->identification,
                'order_id'       => (int) $row->id,
                'order_code'     => (string) $row->code,
                'since'          => $row->joined_at !== null ? substr((string) $row->joined_at, 0, 10) : null,
                // null with a location = a place not registered; no location = an order not started.
                'paddock_name'   => $row->paddock_name !== null ? (string) $row->paddock_name : null,
                'has_location'   => $row->location_id !== null,
                // The bull's own batch (its Torada), which keeps him while he serves (P19).
                'batch_id'       => $row->batch_id !== null ? (int) $row->batch_id : null,
            ])
            ->values()
            ->map(function (array $bull) use (&$alone, $companyId): array {
                // His order's service ended with him still there: a new order may take him (LoneBullsTakeover).
                $alone[$bull['order_id']] ??= (new EloquentServiceOrderPlaceRepository())->bullsLeftAloneIn($bull['order_id'], $companyId) !== null;

                return $bull + ['left_alone' => $alone[$bull['order_id']]];
            })
            ->all();
    }

    public function findBullsRetiredForHealth(int $companyId): array
    {
        $health = [ServiceOrderMaleStatus::RETIRED_INJURED->value, ServiceOrderMaleStatus::RETIRED_SANITARY->value];
        $rows = DB::table('service_order_males as m')
            ->join('service_orders as o', 'o.id', '=', 'm.service_order_id')
            ->join('caravans as c', 'c.id', '=', 'm.male_caravan_id')
            ->where('o.company_id', $companyId)
            ->whereIn('m.status', $health)
            ->whereNotNull('m.retired_at')
            ->orderByDesc('m.retired_at')
            ->get(['m.male_caravan_id', 'c.identification', 'o.id', 'o.code', 'm.retired_at', 'm.exit_reason'])
            ->unique('male_caravan_id');

        $bulls = [];
        foreach ($rows as $row) {
            $bullId = (int) $row->male_caravan_id;
            $retiredOn = substr((string) $row->retired_at, 0, 10);
            // Cleared since: he went into another order afterwards, or a vet looked at him again.
            $servedAgain = DB::table('service_order_males')
                ->where('male_caravan_id', $bullId)
                ->where('service_order_id', '!=', (int) $row->id)
                ->whereDate('joined_at', '>=', $retiredOn)
                ->exists();
            $evaluatedAgain = DB::table('bull_health_evaluations')
                ->where('company_id', $companyId)
                ->where('caravan_id', $bullId)
                ->whereDate('last_evaluation_date', '>', $retiredOn)
                ->exists();
            if ($servedAgain || $evaluatedAgain) {
                continue;
            }
            $reason = $row->exit_reason !== null ? BullReplacementReason::tryFrom((string) $row->exit_reason) : null;
            $bulls[] = [
                'caravan_id'     => $bullId,
                'identification' => (string) $row->identification,
                'order_id'       => (int) $row->id,
                'order_code'     => (string) $row->code,
                'retired_on'     => $retiredOn,
                'reason'         => $reason?->value,
                'reason_label'   => $reason?->label() ?? 'un motivo de salud',
            ];
        }

        return $bulls;
    }

    public function verifyAnimalsSexAndOwnership(array $caravanIds, int $companyId): array
    {
        if (empty($caravanIds)) {
            return [];
        }

        return DB::table('caravans')
            ->where('company_id', $companyId)
            ->whereIn('id', $caravanIds)
            ->pluck('sex', 'id')
            ->toArray();
    }

    public function createPlanned(array $attributes, int $batchId, array $femaleIds, array $maleIds, array $plannedSemen, array $otherBatchIds, string $reason): int
    {
        $order = ServiceOrder::create($attributes + ['status' => ServiceOrderStatus::PLANNED->value]);
        $companyId = (int) $order->company_id;
        $this->writeServedBatch($order, $batchId, null, null);
        foreach (array_diff(array_unique($otherBatchIds), [$batchId]) as $otherId) {
            ServiceOrderBatch::withoutGlobalScopes()->create([
                'company_id' => $companyId,
                'service_order_id' => $order->id,
                'batch_id' => (int) $otherId,
            ]);
        }

        foreach ($femaleIds as $femaleId) {
            ServiceOrderFemale::create([
                'company_id'            => $companyId,
                'service_order_id'      => $order->id,
                'female_caravan_id'     => $femaleId,
                'planned_semen_item_id' => $plannedSemen[$femaleId] ?? null,
                'reproductive_status'   => 'UNCHECKED',
            ]);
        }
        $this->writePlannedBulls((int) $order->id, $companyId, $maleIds);

        $order->history()->create([
            'company_id'     => $companyId,
            'from_status'    => null,
            'to_status'      => ServiceOrderStatus::PLANNED->value,
            'action_user_id' => $order->requested_by_user_id,
            'action_reason'  => $reason,
        ]);

        return (int) $order->id;
    }

    public function updatePlanned(int $orderId, int $companyId, array $attributes, array $maleIds, int $userId): void
    {
        $order = ServiceOrder::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($orderId);
        $order->update($attributes);

        ServiceOrderMale::withoutGlobalScopes()->where('service_order_id', $orderId)->delete();
        $this->writePlannedBulls($orderId, $companyId, $maleIds);
    }

    /** The order's row in service_order_batches for its batch: planned when $from is null. */
    private function writeServedBatch(ServiceOrder $order, int $batchId, ?string $from, ?string $until, ?ServiceExposureExitReason $reason = null, ServiceEntryKind $entryKind = ServiceEntryKind::CHOSEN): void
    {
        ServiceOrderBatch::withoutGlobalScopes()->create([
            'company_id' => $order->company_id,
            'service_order_id' => $order->id,
            'batch_id' => $batchId,
            'served_from' => $from,
            'served_until' => $until,
            'entry_kind' => $entryKind->value,
            'exit_reason' => $until !== null ? ($reason ?? ServiceExposureExitReason::SERVICE_CLOSED)->value : null,
        ]);
    }

    /** @param int[] $maleIds */
    private function writePlannedBulls(int $orderId, int $companyId, array $maleIds): void
    {
        foreach ($maleIds as $maleId) {
            ServiceOrderMale::create([
                'company_id'       => $companyId,
                'service_order_id' => $orderId,
                'male_caravan_id'  => $maleId,
                'status'           => ServiceOrderMaleStatus::ACTIVE->value,
            ]);
        }
    }

    public function createRegistered(array $attributes, int $batchId, array $femaleIds, array $bulls, ServiceExposureExitReason $exitReason, int $userId, string $reason): int
    {
        $order = ServiceOrder::create($attributes + ['kind' => ServiceOrderKind::REGISTERED->value]);
        $companyId = (int) $order->company_id;
        // A registered service already happened: its batch was served for the whole period.
        $entryKind = ($attributes['is_unplanned'] ?? false) ? ServiceEntryKind::UNPLANNED : ServiceEntryKind::CHOSEN;
        $this->writeServedBatch($order, $batchId, $attributes['actual_start_date'], $attributes['actual_end_date'] ?? null, $exitReason, $entryKind);

        foreach ($femaleIds as $femaleId) {
            ServiceOrderFemale::create([
                'company_id'          => $companyId,
                'service_order_id'    => $order->id,
                'female_caravan_id'   => $femaleId,
                'reproductive_status' => 'UNCHECKED',
                'exposed_from'        => $attributes['actual_start_date'],
                'exposed_until'       => $attributes['actual_end_date'],
                'entry_kind'          => $entryKind->value,
                'exit_reason'         => $exitReason->value,
                // The batch she was served in, as the tacto and the closing group her (P17).
                'exposed_batch_id'    => $batchId,
            ]);
        }

        foreach ($bulls as $bull) {
            ServiceOrderMale::create([
                'company_id'       => $companyId,
                'service_order_id' => $order->id,
                'male_caravan_id'  => $bull['male_caravan_id'],
                'joined_at'        => $bull['joined_at'],
                'retired_at'       => $bull['retired_at'],
                'status'           => ServiceOrderMaleStatus::COMPLETED->value,
            ]);
        }

        $order->history()->create([
            'company_id'     => $companyId,
            'from_status'    => null,
            'to_status'      => $order->status,
            'action_user_id' => $userId,
            'action_reason'  => $reason,
        ]);

        return (int) $order->id;
    }

    /** Statuses whose days are facts: the order ran, or is running. */
    private const HAPPENED_STATUSES = [
        ServiceOrderStatus::APPROVED->value,
        ServiceOrderStatus::BULLS_WITHDRAWN->value,
        ServiceOrderStatus::SERVICE_ENDED->value,
        ServiceOrderStatus::SUCCESS->value,
    ];

    public function findOverlappingOrderOnBatch(int $batchId, int $companyId, string $from, string $until): ?string
    {
        // The days the batch itself was served, not the order's whole span (P17).
        $code = DB::table('service_orders')
            ->join('service_order_batches as sob', 'sob.service_order_id', '=', 'service_orders.id')
            ->where('service_orders.company_id', $companyId)
            ->where('sob.batch_id', $batchId)
            ->whereIn('service_orders.status', self::HAPPENED_STATUSES)
            ->whereNotNull('sob.served_from')
            ->whereDate('sob.served_from', '<', $until)
            ->where(fn ($query) => $query->whereNull('sob.served_until')->orWhereDate('sob.served_until', '>', $from))
            ->value('service_orders.code');

        return $code !== null ? (string) $code : null;
    }

    public function findOverlappingFemales(array $femaleIds, int $companyId, string $from, string $until): array
    {
        if ($femaleIds === []) {
            return [];
        }

        return DB::table('service_order_females')
            ->join('service_orders', 'service_order_females.service_order_id', '=', 'service_orders.id')
            ->join('caravans', 'service_order_females.female_caravan_id', '=', 'caravans.id')
            ->where('service_orders.company_id', $companyId)
            ->whereIn('service_orders.status', self::HAPPENED_STATUSES)
            ->whereIn('service_order_females.female_caravan_id', $femaleIds)
            ->whereDate('service_order_females.exposed_from', '<', $until)
            ->where(fn ($query) => $query->whereNull('service_order_females.exposed_until')->orWhereDate('service_order_females.exposed_until', '>', $from))
            ->get(['caravans.identification', 'service_orders.code'])
            ->map(fn ($row) => ['identification' => (string) $row->identification, 'code' => (string) $row->code])
            ->all();
    }

    public function findOverlappingBullOrder(int $bullId, int $companyId, string $from, string $until): ?string
    {
        $code = DB::table('service_order_males')
            ->join('service_orders', 'service_order_males.service_order_id', '=', 'service_orders.id')
            ->where('service_orders.company_id', $companyId)
            ->whereIn('service_orders.status', self::HAPPENED_STATUSES)
            ->where('service_order_males.male_caravan_id', $bullId)
            ->whereNotNull('service_order_males.joined_at')
            ->whereDate('service_order_males.joined_at', '<', $until)
            ->where(fn ($query) => $query->whereNull('service_order_males.retired_at')->orWhereDate('service_order_males.retired_at', '>', $from))
            ->value('service_orders.code');

        return $code !== null ? (string) $code : null;
    }

    public function findFemalesWithCurrentGestation(array $femaleIds, int $companyId): array
    {
        if ($femaleIds === []) {
            return [];
        }

        return DB::table('caravan_gestations')
            ->join('caravans', 'caravan_gestations.caravan_id', '=', 'caravans.id')
            ->where('caravans.company_id', $companyId)
            ->whereIn('caravans.id', $femaleIds)
            ->where('caravan_gestations.is_current', true)
            ->pluck('caravans.identification')
            ->map(fn ($identification) => (string) $identification)
            ->all();
    }

    public function findCompanyBatchIds(array $batchIds, int $companyId): array
    {
        if ($batchIds === []) {
            return [];
        }

        return Batch::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('id', $batchIds)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function findBullLocations(array $bullIds, int $companyId, string $onDay, string $movedAfterDay): array
    {
        $bulls = Caravan::withoutGlobalScopes()->where('company_id', $companyId)->whereIn('id', $bullIds)->get(['id', 'batch_id']);
        $locations = [];

        foreach ($bulls as $bull) {
            $movements = CaravanMovement::withoutGlobalScopes()->where('caravan_id', $bull->id);
            $last = (clone $movements)->whereDate('movement_date', '<=', $onDay)->orderByDesc('movement_date')->orderByDesc('id')->first();
            $next = (clone $movements)->whereDate('movement_date', '>', $onDay)->orderBy('movement_date')->orderBy('id')->first();
            $batchId = $last?->to_batch_id ?? $next?->from_batch_id ?? $bull->batch_id;

            $locations[] = [
                'caravan_id'       => (int) $bull->id,
                'batch_id'         => $batchId !== null ? (int) $batchId : null,
                'current_batch_id' => $bull->batch_id !== null ? (int) $bull->batch_id : null,
                'moved_after'      => (clone $movements)->whereDate('movement_date', '>', $movedAfterDay)->exists(),
            ];
        }

        return $locations;
    }

    public function countFemalesWithVerdict(int $orderId, int $companyId): int
    {
        $onSheet = ServiceOrderFemale::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('service_order_id', $orderId)
            ->where(fn ($query) => $query
                ->where('reproductive_status', '!=', 'UNCHECKED')
                ->orWhereNotNull('diagnosed_at')
                ->orWhereNotNull('not_diagnosed_reason')
                ->orWhereNotNull('gestation_id'))
            ->pluck('female_caravan_id');

        $inRounds = ServiceOrderFemaleDiagnosis::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('service_order_id', $orderId)
            ->pluck('female_caravan_id');

        $pregnant = DB::table('caravan_gestations')
            ->join('caravans', 'caravans.id', '=', 'caravan_gestations.caravan_id')
            ->where('caravans.company_id', $companyId)
            ->where('caravan_gestations.service_order_id', $orderId)
            ->pluck('caravan_gestations.caravan_id');

        return $onSheet->merge($inRounds)->merge($pregnant)->map(fn ($id) => (int) $id)->unique()->count();
    }

    public function findChildOrderCodes(int $orderId, int $companyId): array
    {
        return ServiceOrder::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('parent_service_order_id', $orderId)
            ->pluck('code')
            ->map(fn ($code) => (string) $code)
            ->all();
    }

    public function findBullStaysToVoid(int $orderId, int $companyId): array
    {
        $order = ServiceOrder::withoutGlobalScopes()->where('company_id', $companyId)->find($orderId);
        if ($order === null) {
            return [];
        }

        // A registered order moved its bulls into the batch it served.
        $servicedBatchId = (int) ServiceOrderBatch::withoutGlobalScopes()->where('service_order_id', $orderId)->orderBy('id')->value('batch_id');
        $rowsByBull = ServiceOrderMale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->get()
            ->groupBy('male_caravan_id');
        $stays = [];

        foreach ($rowsByBull as $bullId => $rows) {
            $bull = Caravan::withoutGlobalScopes()->where('company_id', $companyId)->find((int) $bullId);
            if ($bull === null) {
                continue;
            }

            $movements = [];
            $originBatchId = null;
            foreach ($rows as $row) {
                $entry = $row->joined_at !== null
                    ? $this->bullMovementOn((int) $bullId, $companyId, 'to_batch_id', $servicedBatchId, (string) $row->joined_at)
                    : null;
                if ($entry !== null) {
                    $movements[] = $entry;
                    $originBatchId ??= $entry->from_batch_id !== null ? (int) $entry->from_batch_id : null;
                }
                $exit = $row->retired_at !== null
                    ? $this->bullMovementOn((int) $bullId, $companyId, 'from_batch_id', $servicedBatchId, (string) $row->retired_at)
                    : null;
                if ($exit !== null) {
                    $movements[] = $exit;
                }
            }

            $stays[] = [
                'caravan_id' => (int) $bullId,
                'identification' => (string) $bull->identification,
                'movement_ids' => array_values(array_unique(array_map(fn (CaravanMovement $movement) => (int) $movement->id, $movements))),
                'origin_batch_id' => $originBatchId,
                'died' => $bull->death()->exists() || $rows->contains(fn ($row) => $row->exit_reason === 'DEATH'),
                'later_movement_day' => $this->firstMovementAfter((int) $bullId, $companyId, $movements),
            ];
        }

        return $stays;
    }

    public function undoBullStays(array $stays, int $companyId): array
    {
        $touched = [];

        foreach ($stays as $stay) {
            $bull = Caravan::withoutGlobalScopes()->where('company_id', $companyId)->find($stay['caravan_id']);
            if ($bull === null) {
                continue;
            }

            if ($stay['movement_ids'] !== []) {
                CaravanMovement::withoutGlobalScopes()->whereIn('id', $stay['movement_ids'])->delete();
            }

            // Where his remaining trip leaves him; with nothing left, the batch he came from.
            $last = CaravanMovement::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->where('caravan_id', $bull->id)
                ->orderByDesc('movement_date')
                ->orderByDesc('id')
                ->first();
            $batchId = $last?->to_batch_id ?? $stay['origin_batch_id'] ?? $bull->batch_id;
            $batchId = $batchId !== null ? (int) $batchId : null;

            if ($batchId !== ($bull->batch_id !== null ? (int) $bull->batch_id : null)) {
                if ($bull->batch_id !== null) {
                    $touched[(int) $bull->batch_id] = true;
                }
                $bull->batch_id = $batchId;
                $bull->batch_assigned_at = $last?->movement_date ?? $bull->batch_assigned_at;
                $bull->save();
            }
            if ($batchId !== null) {
                $touched[$batchId] = true;
            }
        }

        return array_map('intval', array_keys($touched));
    }

    public function markVoided(int $orderId, int $companyId, int $userId, string $reason, array $metadata): void
    {
        $order = ServiceOrder::withoutGlobalScopes()->where('company_id', $companyId)->findOrFail($orderId);
        $fromStatus = (string) $order->status;

        $order->status = ServiceOrderStatus::CANCELLED->value;
        $order->rejection_reason = $reason;
        $order->reviewed_by_user_id = $userId;
        $order->reviewed_at = now();
        $order->save();

        ServiceOrderMale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('status', ServiceOrderMaleStatus::ACTIVE->value)
            ->update(['status' => ServiceOrderMaleStatus::COMPLETED->value]);

        // A voided order never happened: it served no batch and held no place (P17, P18).
        ServiceOrderBatch::withoutGlobalScopes()->where('service_order_id', $orderId)->delete();
        ServiceOrderLocation::withoutGlobalScopes()->where('service_order_id', $orderId)->delete();

        DB::table('service_order_histories')->insert([
            'company_id' => $companyId,
            'service_order_id' => $orderId,
            'from_status' => $fromStatus,
            'to_status' => ServiceOrderStatus::CANCELLED->value,
            'action_user_id' => $userId,
            'action_reason' => "Orden anulada: {$reason}",
            'action_metadata' => json_encode($metadata, JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The movement of a bull into ('to_batch_id') or out of ('from_batch_id') a batch on a day. */
    private function bullMovementOn(int $bullId, int $companyId, string $side, int $batchId, string $day): ?CaravanMovement
    {
        return CaravanMovement::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('caravan_id', $bullId)
            ->where($side, $batchId)
            ->whereDate('movement_date', substr($day, 0, 10))
            ->orderByDesc('id')
            ->first();
    }

    /**
     * First day the bull moved after the order's own movements, by a movement the order did not
     * write. Same day counts when it was recorded later.
     *
     * @param list<CaravanMovement> $own
     */
    private function firstMovementAfter(int $bullId, int $companyId, array $own): ?string
    {
        if ($own === []) {
            return null;
        }

        $anchorDay = max(array_map(fn (CaravanMovement $movement) => substr((string) $movement->movement_date, 0, 10), $own));
        $anchorId = max(array_map(fn (CaravanMovement $movement) => (int) $movement->id, $own));

        $day = CaravanMovement::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('caravan_id', $bullId)
            ->whereNotIn('id', array_map(fn (CaravanMovement $movement) => (int) $movement->id, $own))
            ->where(fn ($query) => $query
                ->whereDate('movement_date', '>', $anchorDay)
                ->orWhere(fn ($sameDay) => $sameDay->whereDate('movement_date', $anchorDay)->where('id', '>', $anchorId)))
            ->min('movement_date');

        return $day !== null ? substr((string) $day, 0, 10) : null;
    }

    public function findLastBullMovementDay(int $bullId, int $companyId): ?string
    {
        $day = CaravanMovement::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('caravan_id', $bullId)
            ->max('movement_date');

        return $day !== null ? substr((string) $day, 0, 10) : null;
    }

    public function findBullMovementDayBetween(int $bullId, int $companyId, string $from, string $until): ?string
    {
        $day = CaravanMovement::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('caravan_id', $bullId)
            ->whereDate('movement_date', '>', substr($from, 0, 10))
            ->whereDate('movement_date', '<', substr($until, 0, 10))
            ->min('movement_date');

        return $day !== null ? substr((string) $day, 0, 10) : null;
    }

    public function recordBullMovement(int $bullId, int $companyId, int $fromBatchId, int $toBatchId, string $date, string $observations): void
    {
        $batch = Batch::withoutGlobalScopes()->with('farm')->find($toBatchId);
        $renspa = $batch?->farm?->renspa;
        if ($renspa === null || $renspa === '') {
            $renspa = DB::table('companies')->where('id', $companyId)->value('renspa');
        }

        // Eloquent create, so the movement observers (service exposure) see it.
        CaravanMovement::create([
            'company_id'    => $companyId,
            'caravan_id'    => $bullId,
            'renspa'        => $renspa !== null && $renspa !== '' ? (string) $renspa : 'NO_DEFINIDO',
            'type'          => 'TRANSFER',
            'movement_date' => $date,
            'from_batch_id' => $fromBatchId,
            'to_batch_id'   => $toBatchId,
            'observations'  => $observations,
        ]);
    }

    public function relocateBull(int $bullId, int $companyId, int $batchId): ?int
    {
        $bull = Caravan::withoutGlobalScopes()->where('company_id', $companyId)->find($bullId);
        if ($bull === null || (int) $bull->batch_id === $batchId) {
            return null;
        }

        $previous = (int) $bull->batch_id;
        $bull->batch_id = $batchId;
        $bull->save();

        return $previous;
    }

    public function lockLastCodeWithPrefix(int $companyId, string $prefix): ?string
    {
        $code = ServiceOrder::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('code', 'like', $prefix . '%')
            ->orderByDesc('code')
            ->lockForUpdate()
            ->value('code');

        return $code !== null ? (string) $code : null;
    }

    public function findActiveServiceOnBatch(int $batchId): ?array
    {
        $row = ServiceOrder::withoutGlobalScopes()
            ->servingBatch($batchId, openOnly: true)
            ->whereIn('status', [ServiceOrderStatus::DRAFT->value, ServiceOrderStatus::APPROVED->value])
            ->orderBy('id')
            ->first(['id', 'status', 'is_controlled_service', 'service_method']);

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'status' => (string) $row->status,
            'is_controlled_service' => (bool) $row->is_controlled_service,
            'service_method' => (string) ($row->service_method ?? 'NATURAL'),
            'entry_kind' => $this->entryKindOfBatch((int) $row->id, $batchId),
        ];
    }

    /** How the batch stands in the order today: its open row, else the last one. */
    private function entryKindOfBatch(int $orderId, int $batchId): string
    {
        return (string) (ServiceOrderBatch::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('batch_id', $batchId)
            ->orderByRaw('CASE WHEN served_until IS NULL THEN 0 ELSE 1 END')
            ->orderByDesc('id')
            ->value('entry_kind') ?? ServiceEntryKind::CHOSEN->value);
    }

    public function findUnclosedOrderOnBatch(int $batchId, ?int $exceptOrderId = null): ?array
    {
        $row = ServiceOrder::withoutGlobalScopes()
            ->holdingBatch($batchId)
            ->whereIn('status', ServiceOrderStatus::unclosedValues())
            ->when($exceptOrderId !== null, fn ($query) => $query->where('id', '!=', $exceptOrderId))
            ->orderBy('id')
            ->first(['id', 'code', 'status']);

        return $row === null ? null : [
            'id' => (int) $row->id,
            'code' => (string) $row->code,
            'status' => (string) $row->status,
            'entry_kind' => $this->entryKindOfBatch((int) $row->id, $batchId),
        ];
    }

    public function findPlannedOrderIdsServingBatch(int $batchId, int $companyId): array
    {
        return ServiceOrder::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->servingBatch($batchId)
            ->where('status', ServiceOrderStatus::PLANNED->value)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function dropBatchFromPlanned(int $orderId, int $batchId, int $companyId): void
    {
        ServiceOrderBatch::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('service_order_id', $orderId)
            ->where('batch_id', $batchId)
            ->whereNull('served_from')
            ->delete();
        ServiceOrderFemale::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('service_order_id', $orderId)
            ->whereIn('female_caravan_id', Caravan::withoutGlobalScopes()->where('batch_id', $batchId)->select('id'))
            ->delete();
    }

    public function findOpenOrderIdsHoldingFemales(?array $femaleIds, int $companyId): array
    {
        return DB::table('service_order_females')
            ->join('service_orders', 'service_order_females.service_order_id', '=', 'service_orders.id')
            ->where('service_orders.company_id', $companyId)
            ->whereIn('service_orders.status', ServiceOrderStatus::openValues())
            ->when($femaleIds !== null, fn ($query) => $query->whereIn('service_order_females.female_caravan_id', $femaleIds))
            ->distinct()
            ->pluck('service_orders.id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function findByBatch(int $batchId, int $companyId): array
    {
        return ServiceOrder::with(self::RELATIONS)
            ->where('company_id', $companyId)
            ->servingBatch($batchId)
            ->orderByDesc('planned_start_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ServiceOrder $model) => ServiceOrderMapper::toEntity($model))
            ->all();
    }

    public function isFemaleInOrder(int $orderId, int $femaleId): bool
    {
        return ServiceOrderFemale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('female_caravan_id', $femaleId)
            ->exists();
    }

    public function closeExposuresOfBatch(int $orderId, int $batchId, string $date, ServiceExposureExitReason $reason): int
    {
        return ServiceOrderFemale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->whereNotNull('exposed_from')
            ->whereNull('exposed_until')
            ->whereIn('female_caravan_id', Caravan::withoutGlobalScopes()->where('batch_id', $batchId)->select('id'))
            ->update(['exposed_until' => $date, 'exit_reason' => $reason->value]);
    }

    public function updateExposedBatch(int $orderId, int $femaleId, int $batchId): void
    {
        ServiceOrderFemale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('female_caravan_id', $femaleId)
            ->update(['exposed_batch_id' => $batchId]);
    }

    public function openFemaleExposure(int $orderId, int $companyId, int $femaleId, string $date, bool $joinedAfterStart, ?int $exposedBatchId = null, ServiceEntryKind $entryKind = ServiceEntryKind::CHOSEN): void
    {
        $existing = ServiceOrderFemale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('female_caravan_id', $femaleId)
            ->first();

        if ($existing !== null) {
            // Back in the batch during the same service: the row is unique per order and female,
            // so it is reopened. The intermediate exit stays in caravan_movements.
            $existing->update([
                'exposed_from'  => $existing->exposed_from ?? $date,
                'exposed_until' => null,
                'exit_reason'   => null,
                'exposed_batch_id' => $exposedBatchId ?? $existing->exposed_batch_id,
                'entry_kind' => $entryKind === ServiceEntryKind::CHOSEN ? $entryKind->value : $existing->entry_kind,
            ]);

            return;
        }

        ServiceOrderFemale::create([
            'company_id'         => $companyId,
            'service_order_id'   => $orderId,
            'female_caravan_id'  => $femaleId,
            'reproductive_status' => 'UNCHECKED',
            'exposed_from'       => $date,
            'joined_after_start' => $joinedAfterStart,
            'exposed_batch_id'   => $exposedBatchId,
            'entry_kind'         => $entryKind->value,
        ]);
    }

    public function closeFemaleExposure(int $orderId, int $femaleId, string $date, ServiceExposureExitReason $reason): bool
    {
        return ServiceOrderFemale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('female_caravan_id', $femaleId)
            ->whereNotNull('exposed_from')
            ->whereNull('exposed_until')
            ->update(['exposed_until' => $date, 'exit_reason' => $reason->value]) > 0;
    }

    public function closeOpenExposures(int $orderId, string $date, ServiceExposureExitReason $reason): int
    {
        // Without bulls the order no longer serves its batches nor holds a place (P17, P18).
        ServiceOrderBatch::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->whereNotNull('served_from')
            ->whereNull('served_until')
            ->update(['served_until' => $date, 'exit_reason' => $reason->value]);
        ServiceOrderLocation::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->whereNull('left_on')
            ->update(['left_on' => $date]);

        return ServiceOrderFemale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->whereNotNull('exposed_from')
            ->whereNull('exposed_until')
            ->update(['exposed_until' => $date, 'exit_reason' => $reason->value]);
    }

    public function listAll(int $companyId): array
    {
        $models = ServiceOrder::with(self::RELATIONS)
            ->where('company_id', $companyId)
            ->orderBy('id', 'desc')
            ->get();

        $places = new EloquentServiceOrderPlaceRepository();

        return $models->map(function ($model) use ($places, $companyId) {
            $entity = ServiceOrderMapper::toEntity($model);
            // Only a running order can have its bulls left alone; the list tells it like the detail does.
            if ($entity->getStatus() === ServiceOrderStatus::APPROVED) {
                $entity->withBullsLeftAlone($places->bullsLeftAloneIn((int) $model->id, $companyId));
            }

            return $entity;
        })->toArray();
    }

    public function recordBullSanitaryStatusAtEntry(int $orderId, int $maleId, ?ReproductiveAptitudeStatus $status): void
    {
        ServiceOrderMale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('male_caravan_id', $maleId)
            ->update(['sanitary_status_at_entry' => $status?->value]);
    }

    public function findOrCreateDiagnosisRound(int $orderId, int $companyId, string $roundDate): int
    {
        $round = ServiceOrderDiagnosisRound::withoutGlobalScopes()->firstOrCreate(
            ['service_order_id' => $orderId, 'round_date' => substr($roundDate, 0, 10)],
            ['company_id' => $companyId]
        );

        return (int) $round->id;
    }

    public function findFemaleVerdict(int $orderId, int $femaleId): ?array
    {
        $row = ServiceOrderFemale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('female_caravan_id', $femaleId)
            ->first();

        if ($row === null) {
            return null;
        }

        return [
            'reproductive_status' => (string) ($row->reproductive_status ?? FemaleReproductiveVerdict::UNCHECKED->value),
            'diagnosed_at' => $row->diagnosed_at?->format('Y-m-d'),
            'exposed_until' => $row->exposed_until?->format('Y-m-d'),
            'gestation_id' => $row->gestation_id !== null ? (int) $row->gestation_id : null,
        ];
    }

    public function findOtherExposures(array $femaleIds, int $exceptOrderId, int $companyId): array
    {
        if ($femaleIds === []) {
            return [];
        }

        $rows = DB::table('service_order_females as f')
            ->join('service_orders as o', 'o.id', '=', 'f.service_order_id')
            ->where('o.company_id', $companyId)
            ->where('o.id', '!=', $exceptOrderId)
            ->whereIn('o.status', [...ServiceOrderStatus::openValues(), ServiceOrderStatus::SUCCESS->value])
            ->whereIn('f.female_caravan_id', $femaleIds)
            ->whereNotNull('f.exposed_from')
            ->where(static fn ($query) => $query
                ->whereNull('f.reproductive_status')
                ->orWhereIn('f.reproductive_status', [FemaleReproductiveVerdict::UNCHECKED->value, FemaleReproductiveVerdict::NOT_DIAGNOSED->value]))
            // A pregnancy ended after those days settles them.
            ->whereNotExists(static fn ($query) => $query->selectRaw('1')
                ->from('caravan_gestations as g')
                ->whereColumn('g.caravan_id', 'f.female_caravan_id')
                ->whereColumn('g.end_date', '>=', 'f.exposed_from'))
            ->orderByDesc('f.exposed_from')
            ->orderByDesc('o.id')
            ->get(['f.female_caravan_id', 'f.exposed_from', 'f.exposed_until', 'f.entry_kind', 'f.reproductive_status', 'o.id', 'o.code', 'o.status']);

        $exposures = [];
        foreach ($rows as $row) {
            $exposures[(int) $row->female_caravan_id][] = new OtherServiceExposure(
                (int) $row->female_caravan_id,
                (int) $row->id,
                (string) $row->code,
                ServiceOrderStatus::from((string) $row->status),
                substr((string) $row->exposed_from, 0, 10),
                $row->exposed_until !== null ? substr((string) $row->exposed_until, 0, 10) : null,
                ServiceEntryKind::tryFrom((string) $row->entry_kind) ?? ServiceEntryKind::CHOSEN,
                $row->reproductive_status !== FemaleReproductiveVerdict::NOT_DIAGNOSED->value,
            );
        }

        return $exposures;
    }

    public function findIdsByCode(array $codes, int $companyId): array
    {
        return $codes === [] ? [] : ServiceOrder::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->whereIn('code', $codes)
            ->pluck('id', 'code')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    public function addHistoryNote(int $orderId, int $companyId, ?int $userId, string $note): void
    {
        $status = (string) ServiceOrder::withoutGlobalScopes()->where('company_id', $companyId)->whereKey($orderId)->value('status');
        ServiceOrderHistory::create([
            'company_id' => $companyId,
            'service_order_id' => $orderId,
            'action_user_id' => $userId,
            'from_status' => $status,
            'to_status' => $status,
            'action_reason' => $note,
        ]);
    }

    public function refreshFinalPregnancyRate(int $orderId, int $companyId): void
    {
        $order = $this->findById($orderId, $companyId);
        if ($order === null || $order->getStatus() !== ServiceOrderStatus::SUCCESS) {
            return;
        }

        ServiceOrder::withoutGlobalScopes()->whereKey($orderId)->update([
            'final_pregnancy_rate' => $order->getDiagnosisSummary($order->getDiagnosisCompletedAt())->pregnancyRate(),
        ]);
    }

    public function findLatestDiagnosedVerdict(int $orderId, int $femaleId): ?FemaleReproductiveVerdict
    {
        $verdict = ServiceOrderFemaleDiagnosis::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('female_caravan_id', $femaleId)
            ->orderByDesc('id')
            ->value('verdict');

        return $verdict !== null ? FemaleReproductiveVerdict::tryFrom((string) $verdict) : null;
    }

    public function recordFemaleVerdict(
        int $orderId,
        int $companyId,
        int $femaleId,
        int $roundId,
        FemaleReproductiveVerdict $verdict,
        string $diagnosedAt,
        ?int $userId,
        ?int $gestationId = null,
        ?string $gestationStage = null,
        ?float $gestationMonths = null,
        ?NotDiagnosedReason $notDiagnosedReason = null,
        ?string $notDiagnosedNotes = null
    ): void {
        $row = ServiceOrderFemale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('female_caravan_id', $femaleId)
            ->firstOrFail();

        ServiceOrderFemaleDiagnosis::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'service_order_id' => $orderId,
            'diagnosis_round_id' => $roundId,
            'service_order_female_id' => $row->id,
            'female_caravan_id' => $femaleId,
            'verdict' => $verdict->value,
            'gestation_stage' => $gestationStage,
            'gestation_months' => $gestationMonths,
            'gestation_id' => $gestationId,
            'not_diagnosed_reason' => $notDiagnosedReason?->value,
            'not_diagnosed_notes' => $notDiagnosedNotes,
            'diagnosed_by_user_id' => $userId,
        ]);

        $row->update([
            'reproductive_status' => $verdict->value,
            'diagnosed_at' => substr($diagnosedAt, 0, 10),
            'diagnosed_by_user_id' => $userId,
            'gestation_id' => $gestationId,
            'not_diagnosed_reason' => $notDiagnosedReason?->value,
            'not_diagnosed_notes' => $notDiagnosedNotes,
        ]);
    }

    public function reopenProvisionalEmpties(int $orderId): array
    {
        $rows = ServiceOrderFemale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('reproductive_status', FemaleReproductiveVerdict::EMPTY->value)
            ->whereNotNull('exposed_until')
            ->whereColumn('diagnosed_at', '<', 'exposed_until')
            ->get(['id', 'female_caravan_id']);

        if ($rows->isEmpty()) {
            return [];
        }

        ServiceOrderFemale::withoutGlobalScopes()
            ->whereIn('id', $rows->pluck('id'))
            ->update([
                'reproductive_status' => FemaleReproductiveVerdict::UNCHECKED->value,
                'diagnosed_at' => null,
            ]);

        return $rows->pluck('female_caravan_id')->map(fn ($id) => (int) $id)->all();
    }

    public function markExitedWhereUnchecked(int $femaleId): void
    {
        $orderIds = ServiceOrder::withoutGlobalScopes()
            ->whereIn('status', ServiceOrderStatus::openValues())
            ->pluck('id');

        ServiceOrderFemale::withoutGlobalScopes()
            ->whereIn('service_order_id', $orderIds)
            ->where('female_caravan_id', $femaleId)
            ->where('reproductive_status', FemaleReproductiveVerdict::UNCHECKED->value)
            ->update(['reproductive_status' => FemaleReproductiveVerdict::EXITED->value]);
    }

    public function reopenLostPregnancy(int $gestationId): void
    {
        $orderIds = ServiceOrder::withoutGlobalScopes()
            ->whereIn('status', ServiceOrderStatus::openValues())
            ->pluck('id');

        ServiceOrderFemale::withoutGlobalScopes()
            ->whereIn('service_order_id', $orderIds)
            ->where('gestation_id', $gestationId)
            ->where('reproductive_status', FemaleReproductiveVerdict::PREGNANT->value)
            ->update([
                'reproductive_status' => FemaleReproductiveVerdict::UNCHECKED->value,
                'diagnosed_at' => null,
            ]);
    }

    public function servedBatchIdsOf(int $orderId): array
    {
        // Planned rows count too: an order that never started still names its batch.
        return ServiceOrderBatch::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where(fn ($query) => $query->whereNull('exit_reason')->orWhere('exit_reason', '!=', ServiceExposureExitReason::LEFT_PADDOCK->value))
            ->orderBy('id')
            ->pluck('batch_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function findNonPregnantFemalesWithBulls(int $orderId, array $verdicts = [], ?int $inBatchId = null): array
    {
        $served = $this->servedBatchIdsOf($orderId);
        if ($inBatchId !== null) {
            $served = array_values(array_intersect($served, [$inBatchId]));
        }

        $query = DB::table('service_order_females')
            ->join('caravans', 'caravans.id', '=', 'service_order_females.female_caravan_id')
            ->where('service_order_females.service_order_id', $orderId)
            ->whereIn('caravans.batch_id', $served)
            ->whereNotIn('service_order_females.reproductive_status', [
                FemaleReproductiveVerdict::PREGNANT->value,
                FemaleReproductiveVerdict::EXITED->value,
            ]);

        if ($verdicts !== []) {
            $query->whereIn('service_order_females.reproductive_status', $verdicts);
        }

        return $query->pluck('service_order_females.female_caravan_id')->map(fn ($id) => (int) $id)->all();
    }

    public function completeActiveBulls(int $orderId, string $date): void
    {
        ServiceOrderMale::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->where('status', 'ACTIVE')
            ->update(['status' => 'COMPLETED', 'retired_at' => substr($date, 0, 10)]);
    }

    public function getDiagnosisDetail(int $orderId, int $companyId): array
    {
        $rounds = ServiceOrderDiagnosisRound::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->orderBy('round_date')
            ->get(['id', 'round_date']);

        $roundNumber = [];
        $roundDate = [];
        foreach ($rounds->values() as $index => $round) {
            $roundNumber[(int) $round->id] = $index + 1;
            $roundDate[(int) $round->id] = $round->round_date->format('Y-m-d');
        }

        // Full history in loading order: per female, the last row is the current verdict and the
        // one before it the previous. Per round each female counts once, by her last verdict of that day;
        // a tacto after another one is a re-check, a verdict that only says it counts elsewhere is not.
        $history = ServiceOrderFemaleDiagnosis::withoutGlobalScopes()
            ->where('service_order_id', $orderId)
            ->orderBy('id')
            ->get(['id', 'diagnosis_round_id', 'female_caravan_id', 'verdict', 'not_diagnosed_reason']);

        $byFemale = [];
        $roundVerdicts = [];
        $roundRechecks = [];
        $checked = [];
        foreach ($history as $entry) {
            $femaleId = (int) $entry->female_caravan_id;
            $roundId = (int) $entry->diagnosis_round_id;
            $roundVerdicts[$roundId][$femaleId] = (string) $entry->verdict;
            if (NotDiagnosedReason::tryFrom((string) $entry->not_diagnosed_reason)?->countsInOtherOrder() !== true) {
                if (isset($checked[$femaleId])) {
                    $roundRechecks[$roundId][$femaleId] = true;
                }
                $checked[$femaleId] = true;
            }
            $byFemale[$femaleId][] = [
                'verdict' => (string) $entry->verdict,
                'round_number' => $roundNumber[$roundId] ?? null,
                'round_date' => $roundDate[$roundId] ?? null,
            ];
        }

        $roundsOut = [];
        foreach ($rounds as $round) {
            $id = (int) $round->id;
            $verdicts = $roundVerdicts[$id] ?? [];
            $pregnant = count(array_keys($verdicts, FemaleReproductiveVerdict::PREGNANT->value, true));
            $empty = count(array_keys($verdicts, FemaleReproductiveVerdict::EMPTY->value, true));
            $roundsOut[] = [
                'id' => $id,
                'number' => $roundNumber[$id],
                'round_date' => $roundDate[$id],
                'diagnosed' => count($verdicts),
                'pregnant' => $pregnant,
                'empty' => $empty,
                'not_diagnosed' => count($verdicts) - $pregnant - $empty,
                'rechecks' => count($roundRechecks[$id] ?? []),
            ];
        }

        $rows = DB::table('service_order_females')
            ->join('caravans', 'caravans.id', '=', 'service_order_females.female_caravan_id')
            ->leftJoin('batches', 'batches.id', '=', 'caravans.batch_id')
            ->leftJoin('batches as exposed_batches', 'exposed_batches.id', '=', 'service_order_females.exposed_batch_id')
            ->leftJoin('caravan_gestations', 'caravan_gestations.id', '=', 'service_order_females.gestation_id')
            ->where('service_order_females.service_order_id', $orderId)
            ->orderBy('caravans.identification')
            ->get([
                'service_order_females.female_caravan_id',
                'service_order_females.reproductive_status',
                'service_order_females.diagnosed_at',
                'service_order_females.exposed_from',
                'service_order_females.exposed_until',
                'service_order_females.exit_reason',
                'service_order_females.entry_kind',
                'service_order_females.gestation_id',
                'service_order_females.not_diagnosed_reason',
                'service_order_females.not_diagnosed_notes',
                'service_order_females.assigned_male_caravan_id',
                'caravans.identification',
                'caravans.batch_id',
                'batches.name as batch_name',
                'service_order_females.exposed_batch_id',
                'exposed_batches.name as exposed_batch_name',
                'caravan_gestations.gestation_stage',
                'caravan_gestations.gestation_months',
            ]);

        $gestationIds = $rows->pluck('gestation_id')->filter()->all();
        $confirmedSires = $gestationIds === []
            ? collect()
            : DB::table('gestation_sires as gs')
                ->leftJoin('caravans as c', 'c.id', '=', 'gs.sire_id')
                ->leftJoin('semen_sires as ss', 'ss.id', '=', 'gs.semen_sire_id')
                ->whereIn('gs.gestation_id', $gestationIds)
                ->where('gs.is_confirmed', true)
                ->get([
                    'gs.gestation_id',
                    'gs.sire_id',
                    'gs.semen_sire_id',
                    'c.identification as caravan_identification',
                    'ss.name as semen_sire_name',
                ])
                ->keyBy('gestation_id');

        $females = [];
        foreach ($rows as $row) {
            $femaleId = (int) $row->female_caravan_id;
            $entries = $byFemale[$femaleId] ?? [];
            $confirmedRow = $row->gestation_id !== null ? ($confirmedSires->get($row->gestation_id)) : null;
            $confirmedSireId = $confirmedRow?->sire_id !== null ? (int) $confirmedRow->sire_id : null;
            $confirmedSemenSireId = $confirmedRow?->semen_sire_id !== null ? (int) $confirmedRow->semen_sire_id : null;
            $confirmedSireLabel = $confirmedSireId !== null
                ? (string) $confirmedRow->caravan_identification
                : ($confirmedSemenSireId !== null ? (string) $confirmedRow->semen_sire_name : null);
            $previous = count($entries) >= 2 ? $entries[count($entries) - 2] : null;
            // A female reopened as pending keeps her last verdict only in the history.
            $current = (string) ($row->reproductive_status ?? FemaleReproductiveVerdict::UNCHECKED->value);
            if ($current === FemaleReproductiveVerdict::UNCHECKED->value && $entries !== []) {
                $previous = $entries[count($entries) - 1];
            }

            $females[] = [
                'female_caravan_id' => $femaleId,
                'identification' => (string) $row->identification,
                'current_batch_id' => $row->batch_id !== null ? (int) $row->batch_id : null,
                'current_batch_name' => $row->batch_name,
                // The batch she was with the bulls in: the tacto is grouped by it.
                'exposed_batch_id' => $row->exposed_batch_id !== null ? (int) $row->exposed_batch_id : null,
                'exposed_batch_name' => $row->exposed_batch_name,
                'reproductive_status' => $current,
                'diagnosed_at' => $row->diagnosed_at !== null ? substr((string) $row->diagnosed_at, 0, 10) : null,
                'exposed_from' => $row->exposed_from !== null ? substr((string) $row->exposed_from, 0, 10) : null,
                'exposed_until' => $row->exposed_until !== null ? substr((string) $row->exposed_until, 0, 10) : null,
                'exit_reason' => $row->exit_reason,
                // Chosen for the service, or left with the bulls without planning it.
                'entry_kind' => (string) ($row->entry_kind ?? ServiceEntryKind::CHOSEN->value),
                'gestation_id' => $row->gestation_id !== null ? (int) $row->gestation_id : null,
                'gestation_stage' => $row->gestation_stage,
                'gestation_months' => $row->gestation_months !== null ? (float) $row->gestation_months : null,
                'not_diagnosed_reason' => $row->not_diagnosed_reason,
                'not_diagnosed_notes' => $row->not_diagnosed_notes,
                'assigned_male_caravan_id' => $row->assigned_male_caravan_id !== null ? (int) $row->assigned_male_caravan_id : null,
                'confirmed_sire_id' => $confirmedSireId,
                'confirmed_semen_sire_id' => $confirmedSemenSireId,
                'confirmed_sire_label' => $confirmedSireLabel,
                'previous_diagnosis' => $previous,
                'diagnoses_count' => count($entries),
            ];
        }

        return ['rounds' => $roundsOut, 'females' => $females];
    }

    public function findWhatsAppShareContext(int $orderId, int $companyId): ?array
    {
        $order = ServiceOrder::withoutGlobalScopes()
            ->with([
                'servedBatches.batch.farm',
                'males' => fn ($q) => $q->withoutGlobalScopes()->with('breedRelation')->orderBy('caravans.identification'),
                'females' => fn ($q) => $q->withoutGlobalScopes()->orderBy('caravans.identification'),
            ])
            ->where('id', $orderId)
            ->where('company_id', $companyId)
            ->first();

        if ($order === null) {
            return null;
        }

        $bulls = $order->males->map(static fn (Caravan $male): array => [
            'id' => (int) $male->id,
            'identification' => (string) ($male->identification ?? "#{$male->id}"),
            'breed' => $male->breedRelation?->name,
            'status' => (string) ($male->pivot->status ?? 'ACTIVE'),
        ])->values()->all();

        $females = $order->females->map(static fn (Caravan $female): array => [
            'id' => (int) $female->id,
            'identification' => (string) ($female->identification ?? "#{$female->id}"),
            'assigned_male_caravan_id' => $female->pivot->assigned_male_caravan_id !== null
                ? (int) $female->pivot->assigned_male_caravan_id
                : null,
            'exposed_from' => $female->pivot->exposed_from !== null
                ? substr((string) $female->pivot->exposed_from, 0, 10)
                : null,
            'exposed_until' => $female->pivot->exposed_until !== null
                ? substr((string) $female->pivot->exposed_until, 0, 10)
                : null,
        ])->values()->all();

        $dateStr = static fn (mixed $value): ?string => $value instanceof \DateTimeInterface
            ? $value->format('Y-m-d')
            : ($value !== null && $value !== '' ? substr((string) $value, 0, 10) : null);

        return [
            'id' => (int) $order->id,
            'code' => (string) $order->code,
            'status' => (string) $order->status,
            'employee_id' => $order->employee_id !== null ? (int) $order->employee_id : null,
            'service_method' => (string) ($order->service_method ?? 'NATURAL'),
            'service_type' => (string) ($order->service_type ?? 'single'),
            'is_controlled_service' => (bool) ($order->is_controlled_service ?? false),
            'batch_name' => implode(' + ', $order->servedBatchNames()),
            'farm_name' => $order->servedBatches->first()?->batch?->farm?->name,
            'planned_start_date' => $dateStr($order->planned_start_date) ?? '',
            'planned_end_date' => $dateStr($order->planned_end_date),
            'actual_start_date' => $dateStr($order->actual_start_date),
            'actual_end_date' => $dateStr($order->actual_end_date),
            'observations' => $order->observations !== null ? (string) $order->observations : null,
            'bulls' => $bulls,
            'females' => $females,
        ];
    }
}
