<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Entities\ServiceOrderBatchEntity;
use App\Core\Entities\ServiceOrderLocationEntity;
use App\Core\Enums\HeiferDestination;
use App\Core\Enums\PaddockStaySource;
use App\Core\Enums\ServiceEntryKind;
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

    public function serveBatch(int $serviceOrderId, int $companyId, int $batchId, ?string $servedFrom, bool $joinedAfterStart = false, ServiceEntryKind $entryKind = ServiceEntryKind::CHOSEN): int
    {
        // A planned row of the same batch starts being served instead of adding a second one.
        $planned = $servedFrom === null ? null : ServiceOrderBatch::query()
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->where('batch_id', $batchId)
            ->whereNull('served_from')
            ->first();
        if ($planned !== null) {
            $planned->update(['served_from' => $servedFrom, 'joined_after_start' => $joinedAfterStart, 'entry_kind' => $entryKind->value]);

            return (int) $planned->id;
        }

        return (int) ServiceOrderBatch::query()->create([
            'company_id' => $companyId,
            'service_order_id' => $serviceOrderId,
            'batch_id' => $batchId,
            'served_from' => $servedFrom,
            'joined_after_start' => $joinedAfterStart,
            'entry_kind' => $entryKind->value,
        ])->id;
    }

    public function setHeiferDestination(int $serviceOrderId, int $batchId, int $companyId, HeiferDestination $destination): void
    {
        ServiceOrderBatch::query()
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->where('batch_id', $batchId)
            ->orderByDesc('id')
            ->first()
            ?->update(['heifer_destination' => $destination->value]);
    }

    public function heiferDestinationsOf(int $serviceOrderId, int $companyId): array
    {
        return ServiceOrderBatch::query()
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->whereNotNull('heifer_destination')
            ->orderBy('id')
            ->toBase()
            ->pluck('heifer_destination', 'batch_id')
            ->map(static fn ($value): HeiferDestination => HeiferDestination::from((string) $value))
            ->all();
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
            ->orderBy('entered_on')
            ->orderBy('id')
            ->value('service_order_id');

        return $orderId !== null ? (int) $orderId : null;
    }

    public function ordersInPaddock(int $paddockId, int $companyId): array
    {
        return ServiceOrderLocation::query()
            ->where('company_id', $companyId)
            ->where('paddock_id', $paddockId)
            ->whereNull('left_on')
            ->orderBy('entered_on')
            ->orderBy('id')
            ->pluck('service_order_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function bullsLeftAloneIn(int $serviceOrderId, int $companyId): ?array
    {
        $rows = DB::table('service_order_batches')
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->whereNotNull('served_from')
            ->get(['served_until']);
        if ($rows->isEmpty() || $rows->contains(static fn (object $row): bool => $row->served_until === null)) {
            return null;
        }
        $location = DB::table('service_order_locations as l')
            ->leftJoin('paddocks as p', 'p.id', '=', 'l.paddock_id')
            ->where('l.company_id', $companyId)
            ->where('l.service_order_id', $serviceOrderId)
            ->whereNull('l.left_on')
            ->orderByDesc('l.entered_on')
            ->first(['l.paddock_id', 'p.name']);
        if ($location === null) {
            return null;
        }

        return [
            'paddock_id' => $location->paddock_id !== null ? (int) $location->paddock_id : null,
            'paddock_name' => $location->name !== null ? (string) $location->name : null,
            'ended_on' => substr((string) $rows->max('served_until'), 0, 10),
        ];
    }

    public function servingBulls(int $companyId): array
    {
        return DB::table('service_order_locations as l')
            ->join('service_orders as o', 'o.id', '=', 'l.service_order_id')
            ->join('service_order_males as m', 'm.service_order_id', '=', 'o.id')
            ->join('caravans as c', 'c.id', '=', 'm.male_caravan_id')
            ->where('l.company_id', $companyId)
            ->whereNull('l.left_on')
            ->whereNotNull('l.paddock_id')
            ->whereIn('o.status', ['DRAFT', 'APPROVED', 'SERVICE_ENDED'])
            ->where('m.status', 'ACTIVE')
            ->whereNull('m.retired_at')
            ->orderBy('l.entered_on')
            ->orderBy('c.identification')
            ->get(['m.male_caravan_id', 'c.identification', 'o.id', 'o.code', 'c.batch_id', 'l.paddock_id', 'l.entered_on'])
            ->unique('male_caravan_id')
            ->map(static fn (object $row): array => [
                'caravan_id' => (int) $row->male_caravan_id,
                'tag' => (string) $row->identification,
                'order_id' => (int) $row->id,
                'code' => (string) $row->code,
                'batch_id' => $row->batch_id !== null ? (int) $row->batch_id : null,
                'paddock_id' => (int) $row->paddock_id,
                'since' => substr((string) $row->entered_on, 0, 10),
            ])
            ->values()
            ->all();
    }

    public function joiningsOf(int $serviceOrderId, int $companyId): array
    {
        $joinings = [];
        $mine = ServiceOrderLocation::query()
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->whereNotNull('paddock_id')
            ->orderBy('entered_on')
            ->get();

        foreach ($mine as $location) {
            $from = $location->entered_on->format('Y-m-d');
            $until = $location->left_on?->format('Y-m-d');
            $others = ServiceOrderLocation::query()
                ->with(['paddock:id,name', 'serviceOrder:id,code'])
                ->where('company_id', $companyId)
                ->where('paddock_id', $location->paddock_id)
                ->where('service_order_id', '!=', $serviceOrderId)
                ->where(static fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>', $from))
                ->when($until !== null, static fn ($q) => $q->where('entered_on', '<', $until))
                ->orderBy('entered_on')
                ->get();

            foreach ($others as $other) {
                $otherUntil = $other->left_on?->format('Y-m-d');
                $joinings[] = [
                    'service_order_id' => (int) $other->service_order_id,
                    'code' => (string) ($other->serviceOrder?->code ?? "#{$other->service_order_id}"),
                    'paddock_id' => (int) $location->paddock_id,
                    'paddock_name' => $other->paddock?->name,
                    'from' => max($from, $other->entered_on->format('Y-m-d')),
                    'until' => match (true) {
                        $until === null => $otherUntil,
                        $otherUntil === null => $until,
                        default => min($until, $otherUntil),
                    },
                ];
            }
        }

        usort($joinings, static fn (array $a, array $b): int => strcmp($a['from'], $b['from']));

        return $joinings;
    }

    public function joinedBullStaysOf(int $serviceOrderId, int $companyId): array
    {
        $stays = [];
        foreach ($this->joiningsOf($serviceOrderId, $companyId) as $joining) {
            $bulls = DB::table('service_order_males as m')
                ->join('caravans as bull', 'bull.id', '=', 'm.male_caravan_id')
                ->where('m.service_order_id', $joining['service_order_id'])
                ->get(['m.male_caravan_id', 'bull.identification', 'm.joined_at', 'm.retired_at']);

            foreach ($bulls as $bull) {
                $joinedAt = $bull->joined_at !== null ? substr((string) $bull->joined_at, 0, 10) : $joining['from'];
                $retiredAt = $bull->retired_at !== null ? substr((string) $bull->retired_at, 0, 10) : null;
                $from = max($joinedAt, $joining['from']);
                $until = match (true) {
                    $retiredAt === null => $joining['until'],
                    $joining['until'] === null => $retiredAt,
                    default => min($retiredAt, $joining['until']),
                };
                // Not a single day together (e.g. a bull that changed order the day they split up).
                if ($until !== null && $until <= $from) {
                    continue;
                }
                $stays[] = [
                    'male_caravan_id' => (int) $bull->male_caravan_id,
                    'identification' => (string) $bull->identification,
                    'joined_at' => $from,
                    'retired_at' => $until,
                    'service_order_id' => $joining['service_order_id'],
                    'code' => $joining['code'],
                ];
            }
        }

        return [...$stays, ...$this->sameDayBullStaysOf($serviceOrderId, $companyId), ...$this->strandedBullStaysOf($serviceOrderId, $companyId)];
    }

    /**
     * Juntadas that split up the day they began and that the user said lasted some hours
     * (SERVICES_JOINED with same_day_together): the other order's bulls, for that single day. A
     * juntada with no answer or marked as a loading mistake adds nothing.
     *
     * @return list<array{male_caravan_id: int, identification: string, joined_at: string, retired_at: string, service_order_id: int, code: string}>
     */
    private function sameDayBullStaysOf(int $serviceOrderId, int $companyId): array
    {
        $incidents = DB::table('service_order_incidents')
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->where('type', 'SERVICES_JOINED')
            ->get(['metadata']);

        $stays = [];
        foreach ($incidents as $incident) {
            $meta = json_decode((string) $incident->metadata, true) ?: [];
            if (($meta['same_day_together'] ?? false) !== true) {
                continue;
            }
            $otherId = (int) ($meta['other_order_id'] ?? 0);
            $day = substr((string) ($meta['date'] ?? ''), 0, 10);
            if ($otherId === 0 || $day === '') {
                continue;
            }
            $bulls = DB::table('service_order_males as m')
                ->join('caravans as bull', 'bull.id', '=', 'm.male_caravan_id')
                ->where('m.service_order_id', $otherId)
                ->where(static fn ($q) => $q->whereNull('m.joined_at')->orWhereDate('m.joined_at', '<=', $day))
                ->where(static fn ($q) => $q->whereNull('m.retired_at')->orWhereDate('m.retired_at', '>=', $day))
                ->get(['m.male_caravan_id', 'bull.identification']);
            foreach ($bulls as $bull) {
                $stays[] = [
                    'male_caravan_id' => (int) $bull->male_caravan_id,
                    'identification' => (string) $bull->identification,
                    'joined_at' => $day,
                    'retired_at' => $day,
                    'service_order_id' => $otherId,
                    'code' => (string) ($meta['other_order_code'] ?? "#{$otherId}"),
                ];
            }
        }

        return $stays;
    }

    /**
     * Females of this order that stayed with another order's bulls after it ended its service
     * (FEMALES_LEFT_WITH_BULLS): those bulls, from that day until the batch left the paddock, for the
     * females of that batch only.
     *
     * @return list<array{male_caravan_id: int, identification: string, joined_at: string, retired_at: ?string, service_order_id: int, code: string, batch_id: int}>
     */
    private function strandedBullStaysOf(int $serviceOrderId, int $companyId): array
    {
        $incidents = DB::table('service_order_incidents')
            ->where('company_id', $companyId)
            ->where('service_order_id', $serviceOrderId)
            ->where('type', 'FEMALES_LEFT_WITH_BULLS')
            ->get(['paddock_id', 'metadata']);

        $stays = [];
        foreach ($incidents as $incident) {
            $meta = json_decode((string) $incident->metadata, true) ?: [];
            if ((int) ($meta['left_order_id'] ?? 0) !== $serviceOrderId || $incident->paddock_id === null) {
                continue;
            }
            $paddockId = (int) $incident->paddock_id;
            $otherId = (int) ($meta['other_order_id'] ?? 0);
            $date = substr((string) ($meta['date'] ?? ''), 0, 10);

            // The other order's bulls were there that day; they stop counting when they leave it.
            $otherLocation = $this->rowCovering('service_order_locations', 'service_order_id', $otherId, $paddockId, $date, $companyId);
            if ($otherLocation === null) {
                continue;
            }
            $bulls = DB::table('service_order_males as m')
                ->join('caravans as bull', 'bull.id', '=', 'm.male_caravan_id')
                ->where('m.service_order_id', $otherId)
                ->get(['m.male_caravan_id', 'bull.identification', 'm.joined_at', 'm.retired_at']);

            foreach ((array) ($meta['batch_ids'] ?? []) as $batchId) {
                $stay = $this->rowCovering('batch_paddock_stays', 'batch_id', (int) $batchId, $paddockId, $date, $companyId);
                if ($stay === null) {
                    continue;
                }
                foreach ($bulls as $bull) {
                    $from = max($bull->joined_at !== null ? substr((string) $bull->joined_at, 0, 10) : $date, $date);
                    $ends = array_filter([
                        $bull->retired_at !== null ? substr((string) $bull->retired_at, 0, 10) : null,
                        $otherLocation->left_on !== null ? substr((string) $otherLocation->left_on, 0, 10) : null,
                        $stay->left_on !== null ? substr((string) $stay->left_on, 0, 10) : null,
                    ]);
                    $until = $ends !== [] ? min($ends) : null;
                    if ($until !== null && $until <= $from) {
                        continue;
                    }
                    $stays[] = [
                        'male_caravan_id' => (int) $bull->male_caravan_id,
                        'identification' => (string) $bull->identification,
                        'joined_at' => $from,
                        'retired_at' => $until,
                        'service_order_id' => $otherId,
                        'code' => (string) ($meta['other_order_code'] ?? ''),
                        'batch_id' => (int) $batchId,
                    ];
                }
            }
        }

        return $stays;
    }

    /** The row of a place table (an order's location, a batch's stay) in the paddock on that day. */
    private function rowCovering(string $table, string $ownerColumn, int $ownerId, int $paddockId, string $date, int $companyId): ?object
    {
        return DB::table($table)
            ->where('company_id', $companyId)
            ->where($ownerColumn, $ownerId)
            ->where('paddock_id', $paddockId)
            ->where('entered_on', '<=', $date)
            ->where(static fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>', $date))
            ->orderByDesc('entered_on')
            ->first(['left_on']);
    }

    public function batchesStillIn(array $batchIds, int $paddockId, int $companyId): array
    {
        if ($batchIds === []) {
            return [];
        }

        return DB::table('batch_paddock_stays')
            ->where('company_id', $companyId)
            ->whereIn('batch_id', $batchIds)
            ->where('paddock_id', $paddockId)
            ->whereNull('left_on')
            ->pluck('batch_id')
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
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
            entryKind: ServiceEntryKind::tryFrom((string) $row->entry_kind) ?? ServiceEntryKind::CHOSEN,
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

    public function passBull(int $bullId, int $fromOrderId, int $toOrderId, string $date, int $companyId, string $note): void
    {
        $from = DB::table('service_order_males')
            ->where('company_id', $companyId)
            ->where('service_order_id', $fromOrderId)
            ->where('male_caravan_id', $bullId)
            ->first();
        $now = now();
        DB::table('service_order_males')
            ->where('id', $from?->id)
            ->update(['status' => 'COMPLETED', 'retired_at' => $date, 'exit_notes' => $note, 'updated_at' => $now]);

        $existing = DB::table('service_order_males')
            ->where('service_order_id', $toOrderId)
            ->where('male_caravan_id', $bullId)
            ->value('id');
        if ($existing !== null) {
            DB::table('service_order_males')->where('id', $existing)->update([
                'status' => 'ACTIVE', 'retired_at' => null, 'exit_reason' => null, 'exit_notes' => null, 'updated_at' => $now,
            ]);

            return;
        }
        DB::table('service_order_males')->insert([
            'company_id' => $companyId,
            'service_order_id' => $toOrderId,
            'male_caravan_id' => $bullId,
            'joined_at' => $date,
            'snapshot_scrotal_circumference' => $from?->snapshot_scrotal_circumference,
            'service_capacity' => $from?->service_capacity,
            'sanitary_status_at_entry' => $from?->sanitary_status_at_entry,
            'status' => 'ACTIVE',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function heifersIn(array $batchIds, int $companyId): array
    {
        if ($batchIds === []) {
            return [];
        }

        return DB::table('caravans as c')
            ->join('animal_categories as cat', 'cat.id', '=', 'c.category_id')
            ->where('c.company_id', $companyId)
            ->whereIn('c.batch_id', $batchIds)
            ->where('c.sex', AnimalSex::FEMALE->value)
            ->where('cat.code', 'VAQUILLONA')
            ->groupBy('c.batch_id')
            ->pluck(DB::raw('count(*) as heifers'), 'c.batch_id')
            ->mapWithKeys(static fn ($count, $batchId): array => [(int) $batchId => (int) $count])
            ->all();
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
