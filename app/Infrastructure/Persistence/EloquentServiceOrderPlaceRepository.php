<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\ServiceOrderBatchEntity;
use App\Core\Entities\ServiceOrderLocationEntity;
use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceExposureExitReason;
use App\Core\Interfaces\IServiceOrderPlaceRepository;
use App\Core\Enums\AnimalSex;
use App\Models\Caravan;
use App\Models\ServiceOrderBatch;
use App\Models\ServiceOrderLocation;
use Illuminate\Support\Facades\DB;

final class EloquentServiceOrderPlaceRepository implements IServiceOrderPlaceRepository
{
    public function batchesOf(int $serviceOrderId, int $companyId): array
    {
        return $this->batchRows($serviceOrderId, $companyId)->get()->map(fn (ServiceOrderBatch $row) => $this->toBatch($row))->all();
    }

    public function runningBatchesOf(int $serviceOrderId, int $companyId): array
    {
        return $this->batchRows($serviceOrderId, $companyId)
            ->whereNotNull('served_from')
            ->whereNull('served_until')
            ->get()
            ->map(fn (ServiceOrderBatch $row) => $this->toBatch($row))
            ->all();
    }

    public function runningOrderServing(int $batchId, int $companyId): ?int
    {
        $orderId = ServiceOrderBatch::query()
            ->where('company_id', $companyId)
            ->where('batch_id', $batchId)
            ->whereNotNull('served_from')
            ->whereNull('served_until')
            ->value('service_order_id');

        return $orderId !== null ? (int) $orderId : null;
    }

    public function serveBatch(int $serviceOrderId, int $companyId, int $batchId, ?string $servedFrom, bool $joinedAfterStart = false): int
    {
        // A planned row of the same batch starts being served instead of adding a second one.
        $planned = $servedFrom === null ? null : ServiceOrderBatch::query()
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->where('batch_id', $batchId)
            ->whereNull('served_from')
            ->first();
        if ($planned !== null) {
            $planned->update(['served_from' => $servedFrom, 'joined_after_start' => $joinedAfterStart]);

            return (int) $planned->id;
        }

        return (int) ServiceOrderBatch::query()->create([
            'company_id' => $companyId,
            'service_order_id' => $serviceOrderId,
            'batch_id' => $batchId,
            'served_from' => $servedFrom,
            'joined_after_start' => $joinedAfterStart,
        ])->id;
    }

    public function stampExposedBatches(int $serviceOrderId, int $companyId): void
    {
        DB::table('service_order_females')
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->whereNull('exposed_batch_id')
            ->update(['exposed_batch_id' => DB::raw('(SELECT c.batch_id FROM caravans c WHERE c.id = service_order_females.female_caravan_id)')]);
    }

    public function stopServing(int $rowId, int $companyId, string $servedUntil, ServiceExposureExitReason $reason): void
    {
        ServiceOrderBatch::query()
            ->where('company_id', $companyId)
            ->whereKey($rowId)
            ->whereNull('served_until')
            ->update(['served_until' => $servedUntil, 'exit_reason' => $reason->value]);
    }

    public function currentLocationOf(int $serviceOrderId, int $companyId): ?ServiceOrderLocationEntity
    {
        $row = $this->locationRows($serviceOrderId, $companyId)->whereNull('left_on')->first();

        return $row !== null ? $this->toLocation($row) : null;
    }

    public function locationsOf(int $serviceOrderId, int $companyId): array
    {
        return $this->locationRows($serviceOrderId, $companyId)->get()->map(fn (ServiceOrderLocation $row) => $this->toLocation($row))->all();
    }

    public function orderInPaddock(int $paddockId, int $companyId): ?int
    {
        $orderId = ServiceOrderLocation::query()
            ->where('company_id', $companyId)
            ->where('paddock_id', $paddockId)
            ->whereNull('left_on')
            ->value('service_order_id');

        return $orderId !== null ? (int) $orderId : null;
    }

    public function openLocation(int $serviceOrderId, int $companyId, ?int $paddockId, string $enteredOn, PaddockStaySource $source, ?int $userId): int
    {
        return (int) ServiceOrderLocation::query()->create([
            'company_id' => $companyId,
            'service_order_id' => $serviceOrderId,
            'paddock_id' => $paddockId,
            'entered_on' => $enteredOn,
            'source' => $source->value,
            'moved_by_user_id' => $userId,
        ])->id;
    }

    public function closeLocation(int $locationId, int $companyId, string $leftOn): void
    {
        ServiceOrderLocation::query()
            ->where('company_id', $companyId)
            ->whereKey($locationId)
            ->whereNull('left_on')
            ->update(['left_on' => $leftOn]);
    }

    private function batchRows(int $serviceOrderId, int $companyId): \Illuminate\Database\Eloquent\Builder
    {
        return ServiceOrderBatch::query()
            ->with('batch:id,name')
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->orderBy('id');
    }

    private function locationRows(int $serviceOrderId, int $companyId): \Illuminate\Database\Eloquent\Builder
    {
        return ServiceOrderLocation::query()
            ->with(['paddock:id,name', 'movedBy:id,name'])
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->orderBy('entered_on')
            ->orderBy('id');
    }

    private function toBatch(ServiceOrderBatch $row): ServiceOrderBatchEntity
    {
        return new ServiceOrderBatchEntity(
            id: (int) $row->id,
            companyId: (int) $row->company_id,
            serviceOrderId: (int) $row->service_order_id,
            batchId: (int) $row->batch_id,
            servedFrom: $row->served_from?->format('Y-m-d'),
            servedUntil: $row->served_until?->format('Y-m-d'),
            joinedAfterStart: (bool) $row->joined_after_start,
            exitReason: $row->exit_reason !== null ? ServiceExposureExitReason::from((string) $row->exit_reason) : null,
            batchName: $row->batch?->name,
        );
    }

    private function toLocation(ServiceOrderLocation $row): ServiceOrderLocationEntity
    {
        return new ServiceOrderLocationEntity(
            id: (int) $row->id,
            companyId: (int) $row->company_id,
            serviceOrderId: (int) $row->service_order_id,
            paddockId: $row->paddock_id !== null ? (int) $row->paddock_id : null,
            enteredOn: $row->entered_on->format('Y-m-d'),
            leftOn: $row->left_on?->format('Y-m-d'),
            source: PaddockStaySource::from((string) $row->source),
            movedByUserId: $row->moved_by_user_id !== null ? (int) $row->moved_by_user_id : null,
            paddockName: $row->paddock?->name,
            movedByName: $row->movedBy?->name,
        );
    }

    public function femaleIdsInBatch(int $batchId, int $companyId): array
    {
        return Caravan::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('batch_id', $batchId)
            ->where('sex', AnimalSex::FEMALE->value)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }
}
