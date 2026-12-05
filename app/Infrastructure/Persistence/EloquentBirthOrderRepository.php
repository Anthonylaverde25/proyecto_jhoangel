<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Application\Mappers\BirthOrderMapper;
use App\Core\Entities\BirthOrderEntity;
use App\Core\Enums\BirthOrderAnimalStatus;
use App\Core\Enums\ServiceOrderStatus;
use App\Core\Enums\TransferOrderStatus;
use App\Core\Interfaces\IBirthOrderRepository;
use App\Models\BirthOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class EloquentBirthOrderRepository implements IBirthOrderRepository
{
    private const DETAIL_RELATIONS = [
        'requestedByUser',
        'assignee',
        'completedByEmployee',
        'notifiedEmployee',
        'animals.sourceBatch',
        'animals.mother.batch',
        'animals.mother.categoryRelation',
        'animals.mother.subcategoryRelation',
        'animals.gestation.sires',
        'animals.gestation.semenSires',
        'animals.gestation.lossReason',
        'animals.calf',
        'animals.calfBatch',
        'history.actionUser',
    ];

    public function save(BirthOrderEntity $order, ?int $actionUserId, ?string $reason = null, ?array $metadata = null): BirthOrderEntity
    {
        $id = DB::transaction(function () use ($order, $actionUserId, $reason, $metadata): int {
            $isNew = $order->getId() === null;
            $model = $isNew
                ? new BirthOrder()
                : BirthOrder::where('company_id', $order->getCompanyId())->findOrFail($order->getId());
            $oldStatus = $isNew ? null : $model->status;

            $model->fill([
                'company_id' => $order->getCompanyId(),
                'code' => $order->getCode(),
                'status' => $order->getStatus()->value,
                'kind' => $order->getKind()->value,
                'period_start' => $order->getPeriodStart(),
                'period_end' => $order->getPeriodEnd(),
                'planned_head_count' => $order->getPlannedHeadCount(),
                'requested_by_user_id' => $order->getRequestedByUserId(),
                'employee_id' => $order->getEmployeeId(),
                'completed_by_employee_id' => $order->getCompletedByEmployeeId(),
                'notified_employee_id' => $order->getNotifiedEmployeeId(),
                'notified_at' => $order->getNotifiedAt(),
                'emitted_at' => $order->getEmittedAt(),
                'printed_at' => $order->getPrintedAt(),
                'first_executed_at' => $order->getFirstExecutedAt(),
                'closed_at' => $order->getClosedAt(),
                'responsable' => $order->getResponsable(),
                'observations' => $order->getObservations(),
                'closing_reason' => $order->getClosingReason(),
            ]);
            $model->save();

            // A draft that was rewritten gets its roll replaced whole: it held nothing.
            if (!$isNew && $order->isRosterReplaced()) {
                $model->animals()->delete();
            }

            $this->syncAnimals($model, $order, $isNew || $order->isRosterReplaced());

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
            ?? throw new \RuntimeException('The birth order could not be read back after saving.');
    }

    public function findById(int $id, int $companyId): ?BirthOrderEntity
    {
        $model = BirthOrder::with(self::DETAIL_RELATIONS)
            ->where('company_id', $companyId)
            ->find($id);

        return $model !== null ? BirthOrderMapper::toEntity($model) : null;
    }

    public function findByCode(string $code, int $companyId): ?BirthOrderEntity
    {
        $model = BirthOrder::with(self::DETAIL_RELATIONS)
            ->where('company_id', $companyId)
            ->where('code', strtoupper(trim($code)))
            ->first();

        return $model !== null ? BirthOrderMapper::toEntity($model) : null;
    }

    public function list(int $companyId, ?string $status = null, ?string $kind = null, bool $overdueOnly = false, bool $withRoll = false): array
    {
        // Unless the roll is asked for, it is loaded with its source batch but without the females:
        // the list needs how many calved and from where, not who.
        $relations = $withRoll
            ? array_values(array_diff(self::DETAIL_RELATIONS, ['history.actionUser']))
            : ['requestedByUser', 'assignee', 'completedByEmployee', 'notifiedEmployee', 'animals.sourceBatch'];

        return BirthOrder::with($relations)
            ->where('company_id', $companyId)
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($kind !== null, fn (Builder $query) => $query->where('kind', $kind))
            ->when($overdueOnly, fn (Builder $query) => $query->whereHas(
                'animals',
                fn (Builder $line) => $line->where('status', BirthOrderAnimalStatus::OVERDUE->value)
            ))
            ->orderByDesc('id')
            ->get()
            ->map(fn (BirthOrder $model) => BirthOrderMapper::toEntity($model))
            ->all();
    }

    public function lastCodeWithPrefix(string $prefix, int $companyId): ?string
    {
        $code = BirthOrder::where('company_id', $companyId)
            ->where('code', 'like', $prefix . '%')
            ->lockForUpdate()
            ->orderByDesc('code')
            ->value('code');

        return $code !== null ? (string) $code : null;
    }

    public function findCommittedMothers(array $motherIds, int $companyId, ?int $exceptOrderId = null): array
    {
        if ($motherIds === []) {
            return [];
        }

        return DB::table('birth_order_animals')
            ->join('birth_orders', 'birth_order_animals.birth_order_id', '=', 'birth_orders.id')
            ->where('birth_orders.company_id', $companyId)
            ->whereIn('birth_orders.status', [TransferOrderStatus::ISSUED->value, TransferOrderStatus::PARTIAL->value])
            ->whereIn('birth_order_animals.status', BirthOrderAnimalStatus::openValues())
            ->whereIn('birth_order_animals.mother_caravan_id', $motherIds)
            ->when($exceptOrderId !== null, fn ($query) => $query->where('birth_orders.id', '!=', $exceptOrderId))
            ->pluck('birth_orders.code', 'birth_order_animals.mother_caravan_id')
            ->mapWithKeys(fn ($code, $motherId) => [(int) $motherId => (string) $code])
            ->all();
    }

    public function openMothers(int $companyId): array
    {
        return DB::table('birth_order_animals')
            ->join('birth_orders', 'birth_order_animals.birth_order_id', '=', 'birth_orders.id')
            ->where('birth_orders.company_id', $companyId)
            ->whereIn('birth_orders.status', [TransferOrderStatus::ISSUED->value, TransferOrderStatus::PARTIAL->value])
            ->whereIn('birth_order_animals.status', BirthOrderAnimalStatus::openValues())
            ->pluck('birth_orders.code', 'birth_order_animals.mother_caravan_id')
            ->mapWithKeys(fn ($code, $motherId) => [(int) $motherId => (string) $code])
            ->all();
    }

    public function findOpenSeasonOrderCode(?int $serviceOrderId, ?int $batchId, int $companyId): ?string
    {
        $code = DB::table('birth_order_animals')
            ->join('birth_orders', 'birth_order_animals.birth_order_id', '=', 'birth_orders.id')
            ->join('caravan_gestations', 'caravan_gestations.id', '=', 'birth_order_animals.gestation_id')
            ->where('birth_orders.company_id', $companyId)
            ->whereIn('birth_orders.status', [TransferOrderStatus::ISSUED->value, TransferOrderStatus::PARTIAL->value])
            ->when(
                $serviceOrderId !== null,
                fn ($query) => $query->where('caravan_gestations.service_order_id', $serviceOrderId),
                fn ($query) => $query
                    ->whereNull('caravan_gestations.service_order_id')
                    ->when(
                        $batchId !== null,
                        fn ($q) => $q->where('birth_order_animals.source_batch_id', $batchId),
                        fn ($q) => $q->whereNull('birth_order_animals.source_batch_id')
                    )
            )
            ->orderByDesc('birth_orders.id')
            ->value('birth_orders.code');

        return $code !== null ? (string) $code : null;
    }

    public function freeSeasonMothers(?int $serviceOrderId, ?int $batchId, int $companyId): array
    {
        return DB::table('caravans')
            ->join('caravan_gestations', 'caravan_gestations.caravan_id', '=', 'caravans.id')
            ->where('caravans.company_id', $companyId)
            ->where('caravans.sex', 'H')
            ->where('caravan_gestations.is_current', true)
            ->when(
                $serviceOrderId !== null,
                fn ($query) => $query->where('caravan_gestations.service_order_id', $serviceOrderId),
                fn ($query) => $query
                    ->whereNull('caravan_gestations.service_order_id')
                    ->when(
                        $batchId !== null,
                        fn ($q) => $q->where('caravans.batch_id', $batchId),
                        fn ($q) => $q->whereNull('caravans.batch_id')
                    )
            )
            ->whereNotExists(fn ($query) => $query
                ->select(DB::raw(1))
                ->from('birth_order_animals')
                ->join('birth_orders', 'birth_order_animals.birth_order_id', '=', 'birth_orders.id')
                ->whereColumn('birth_order_animals.mother_caravan_id', 'caravans.id')
                ->whereIn('birth_orders.status', [TransferOrderStatus::ISSUED->value, TransferOrderStatus::PARTIAL->value])
                ->whereIn('birth_order_animals.status', BirthOrderAnimalStatus::openValues()))
            ->orderBy('caravans.identification')
            ->pluck('caravans.id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function mothersInOpenServiceOrder(?array $motherIds, int $companyId): array
    {
        if ($motherIds === []) {
            return [];
        }

        return DB::table('caravan_gestations')
            ->join('service_orders', 'service_orders.id', '=', 'caravan_gestations.service_order_id')
            ->where('service_orders.company_id', $companyId)
            ->where('caravan_gestations.is_current', true)
            ->whereIn('service_orders.status', ServiceOrderStatus::openValues())
            ->when($motherIds !== null, fn ($query) => $query->whereIn('caravan_gestations.caravan_id', $motherIds))
            ->get(['caravan_gestations.caravan_id', 'service_orders.id', 'service_orders.code'])
            ->mapWithKeys(fn ($row) => [(int) $row->caravan_id => ['order_id' => (int) $row->id, 'code' => (string) $row->code]])
            ->all();
    }

    public function findOpenLineForGestation(int $motherId, int $gestationId, int $companyId): ?BirthOrderEntity
    {
        $orderId = DB::table('birth_order_animals')
            ->join('birth_orders', 'birth_order_animals.birth_order_id', '=', 'birth_orders.id')
            ->where('birth_orders.company_id', $companyId)
            ->whereIn('birth_orders.status', [TransferOrderStatus::ISSUED->value, TransferOrderStatus::PARTIAL->value])
            ->whereIn('birth_order_animals.status', BirthOrderAnimalStatus::openValues())
            ->where('birth_order_animals.mother_caravan_id', $motherId)
            ->where(fn ($query) => $query
                ->where('birth_order_animals.gestation_id', $gestationId)
                ->orWhereNull('birth_order_animals.gestation_id'))
            ->orderByDesc('birth_orders.id')
            ->value('birth_orders.id');

        return $orderId !== null ? $this->findById((int) $orderId, $companyId) : null;
    }

    public function motherFacts(array $motherIds, int $companyId): array
    {
        if ($motherIds === []) {
            return [];
        }

        $gestationByMother = DB::table('caravan_gestations')
            ->leftJoin('service_orders', 'service_orders.id', '=', 'caravan_gestations.service_order_id')
            ->whereIn('caravan_gestations.caravan_id', $motherIds)
            ->where('caravan_gestations.is_current', true)
            ->orderByDesc('caravan_gestations.id')
            ->get(['caravan_gestations.id', 'caravan_gestations.caravan_id', 'caravan_gestations.service_order_id', 'service_orders.code as service_order_code'])
            ->reduce(function (array $carry, $row): array {
                $carry[(int) $row->caravan_id] ??= [
                    'id' => (int) $row->id,
                    'service_order_id' => $row->service_order_id !== null ? (int) $row->service_order_id : null,
                    'service_order_code' => $row->service_order_code !== null ? (string) $row->service_order_code : null,
                ];

                return $carry;
            }, []);

        $facts = [];

        DB::table('caravans')
            ->where('company_id', $companyId)
            ->whereIn('id', $motherIds)
            ->get(['id', 'identification', 'sex', 'batch_id'])
            ->each(function ($row) use (&$facts, $gestationByMother): void {
                $gestation = $gestationByMother[(int) $row->id] ?? null;
                $facts[(int) $row->id] = [
                    'identification' => (string) $row->identification,
                    'sex' => (string) $row->sex,
                    'batch_id' => $row->batch_id !== null ? (int) $row->batch_id : null,
                    'gestation_id' => $gestation['id'] ?? null,
                    'service_order_id' => $gestation['service_order_id'] ?? null,
                    'service_order_code' => $gestation['service_order_code'] ?? null,
                ];
            });

        return $facts;
    }

    public function lossReasonIdByCode(string $code, int $companyId): ?int
    {
        $id = DB::table('gestation_loss_reasons')
            ->where('company_id', $companyId)
            ->where('code', $code)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function lossReasonCodeById(int $id, int $companyId): ?string
    {
        $code = DB::table('gestation_loss_reasons')
            ->where('company_id', $companyId)
            ->where('id', $id)
            ->value('code');

        return $code !== null ? (string) $code : null;
    }

    /**
     * New orders and rewritten drafts insert their roll whole. Afterwards a line only changes its
     * outcome, and a round may add unplanned lines.
     */
    private function syncAnimals(BirthOrder $model, BirthOrderEntity $order, bool $insertAll): void
    {
        $now = now();
        $current = $insertAll ? collect() : $model->animals()->get()->keyBy('mother_caravan_id');
        $inserts = [];

        foreach ($order->getAnimals() as $animal) {
            $row = $current->get($animal->getMotherCaravanId());
            $values = [
                'status' => $animal->getStatus()->value,
                'outcome' => $animal->getOutcome()?->value,
                'event_date' => $animal->getEventDate(),
                'calf_caravan_id' => $animal->getCalfCaravanId(),
                'calf_batch_id' => $animal->getCalfBatchId(),
                // Only a calf that died keeps its sex on the line; a live one has its caravan.
                'calf_sex' => $animal->getCalfCaravanId() === null ? $animal->getCalfSex() : null,
                'loss_reason_code' => $animal->getLossReasonCode(),
                'overdue_reported_at' => $animal->getOverdueReportedAt(),
                'overdue_notes' => $animal->getOverdueNotes(),
                'executed_at' => $animal->getExecutedAt(),
                'observations' => $animal->getObservations(),
            ];

            if ($row === null) {
                $inserts[] = [
                    'company_id' => $model->company_id,
                    'birth_order_id' => $model->id,
                    'mother_caravan_id' => $animal->getMotherCaravanId(),
                    'gestation_id' => $animal->getGestationId(),
                    'source_batch_id' => $animal->getSourceBatchId(),
                    'unplanned' => $animal->isUnplanned(),
                    ...$values,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                continue;
            }

            if ($row->status !== $animal->getStatus()->value) {
                $row->update($values);
            }
        }

        foreach (array_chunk($inserts, 500) as $chunk) {
            DB::table('birth_order_animals')->insert($chunk);
        }
    }
}
