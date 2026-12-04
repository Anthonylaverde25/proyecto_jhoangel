<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\MilestoneWeighingIncidentType;
use App\Core\Enums\MilestoneWeighingStage;
use App\Core\Enums\MilestoneWeighingStatus;
use App\Core\Enums\WeighingMethod;
use App\Core\Enums\WeighingMilestone;
use App\Core\Interfaces\IMilestoneWeighingRepository;
use App\Core\ValueObjects\MilestoneWeighingWindow;
use App\Models\MilestoneWeighing;
use App\Models\MilestoneWeighingIncident;
use App\Models\MilestoneWeighingWindowSetting;
use Illuminate\Support\Facades\DB;

final class EloquentMilestoneWeighingRepository implements IMilestoneWeighingRepository
{
    public function window(int $companyId, WeighingMilestone $milestone): MilestoneWeighingWindow
    {
        $row = MilestoneWeighingWindowSetting::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('milestone', $milestone->value)
            ->first();

        return $row === null
            ? MilestoneWeighingWindow::default($milestone)
            : new MilestoneWeighingWindow($milestone, $row->on_time_days, $row->late_days, $row->critical_days, $row->last_warning_days);
    }

    public function saveWindow(int $companyId, MilestoneWeighingWindow $window): void
    {
        MilestoneWeighingWindowSetting::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $companyId, 'milestone' => $window->milestone->value],
            [
                'on_time_days' => $window->onTimeDays,
                'late_days' => $window->lateDays,
                'critical_days' => $window->criticalDays,
                'last_warning_days' => $window->lastWarningDays,
            ]
        );
    }

    public function open(
        int $companyId,
        int $caravanId,
        WeighingMilestone $milestone,
        string $eventDate,
        ?int $weaningOrderId = null,
        ?int $birthOrderId = null,
    ): MilestoneWeighingStatus {
        $eventDate = substr($eventDate, 0, 10);

        // The weight taken at the event (or already loaded after it) closes the milestone now.
        $weight = DB::table('caravan_weights')
            ->where('caravan_id', $caravanId)
            ->whereDate('weighing_date', '>=', $eventDate)
            ->whereIn('method', array_map(
                static fn (WeighingMethod $m): string => $m->value,
                array_filter(WeighingMethod::cases(), static fn (WeighingMethod $m): bool => $m->measuresTheAnimal())
            ))
            ->orderBy('weighing_date')
            ->orderBy('id')
            ->first(['id', 'weighing_date']);

        $fields = [
            'company_id' => $companyId,
            'event_date' => $eventDate,
            'weaning_order_id' => $weaningOrderId,
            'birth_order_id' => $birthOrderId,
            'status' => MilestoneWeighingStatus::PENDING->value,
            'caravan_weight_id' => null,
            'weighed_on' => null,
            'elapsed_days' => null,
            'stage' => null,
            'expired_on' => null,
            'incident_id' => null,
            'expiry_incident_id' => null,
        ];

        if ($weight !== null) {
            $weighedOn = substr((string) $weight->weighing_date, 0, 10);
            $elapsed = MilestoneWeighingWindow::daysBetween($eventDate, $weighedOn);
            $stage = $this->window($companyId, $milestone)->stageFor($elapsed);

            if ($stage->countsAsMilestone()) {
                $fields = [
                    ...$fields,
                    'status' => MilestoneWeighingStatus::WEIGHED->value,
                    'caravan_weight_id' => (int) $weight->id,
                    'weighed_on' => $weighedOn,
                    'elapsed_days' => $elapsed,
                    'stage' => $stage->value,
                ];
            }
        }

        MilestoneWeighing::withoutGlobalScopes()->updateOrCreate(
            ['caravan_id' => $caravanId, 'milestone' => $milestone->value],
            $fields
        );

        return MilestoneWeighingStatus::from($fields['status']);
    }

    public function findPending(int $caravanId, string $onOrBefore): ?array
    {
        $row = MilestoneWeighing::withoutGlobalScopes()
            ->where('caravan_id', $caravanId)
            ->where('status', MilestoneWeighingStatus::PENDING->value)
            ->whereDate('event_date', '<=', substr($onOrBefore, 0, 10))
            ->orderByDesc('event_date')
            ->first();

        return $row === null ? null : [
            'id' => (int) $row->id,
            'company_id' => (int) $row->company_id,
            'milestone' => WeighingMilestone::from($row->milestone),
            'event_date' => $row->event_date->format('Y-m-d'),
            'incident_id' => $row->incident_id,
        ];
    }

    public function findLatest(int $companyId, int $caravanId): ?array
    {
        $row = MilestoneWeighing::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('caravan_id', $caravanId)
            ->orderByDesc('event_date')
            ->orderByDesc('id')
            ->first();

        return $row === null ? null : [
            'id' => (int) $row->id,
            'milestone' => WeighingMilestone::from($row->milestone),
            'event_date' => $row->event_date->format('Y-m-d'),
            'status' => MilestoneWeighingStatus::from($row->status),
        ];
    }

    public function markWeighed(int $id, int $weightId, string $weighedOn, int $elapsedDays, MilestoneWeighingStage $stage): void
    {
        MilestoneWeighing::withoutGlobalScopes()->whereKey($id)->update([
            'status' => MilestoneWeighingStatus::WEIGHED->value,
            'caravan_weight_id' => $weightId,
            'weighed_on' => substr($weighedOn, 0, 10),
            'elapsed_days' => $elapsedDays,
            'stage' => $stage->value,
        ]);
    }

    public function pending(?int $companyId, ?WeighingMilestone $milestone = null, ?int $weaningOrderId = null, ?int $birthOrderId = null): array
    {
        $query = DB::table('milestone_weighings as mw')
            ->join('caravans as c', 'c.id', '=', 'mw.caravan_id')
            ->leftJoin('batches as b', 'b.id', '=', 'c.batch_id')
            ->leftJoin('weaning_orders as wo', 'wo.id', '=', 'mw.weaning_order_id')
            ->leftJoin('birth_orders as bo', 'bo.id', '=', 'mw.birth_order_id')
            ->leftJoin('milestone_weighing_incidents as i', 'i.id', '=', 'mw.incident_id')
            ->where('mw.status', MilestoneWeighingStatus::PENDING->value)
            // A calf that died or left the farm is no longer weighed.
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('caravan_deaths as d')->whereColumn('d.caravan_id', 'c.id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('exit_order_animals as x')->whereColumn('x.caravan_id', 'c.id')->where('x.status', 'EXITED'));

        if ($companyId !== null) {
            $query->where('mw.company_id', $companyId);
        }
        if ($milestone !== null) {
            $query->where('mw.milestone', $milestone->value);
        }
        if ($weaningOrderId !== null) {
            $query->where('mw.weaning_order_id', $weaningOrderId);
        }
        if ($birthOrderId !== null) {
            $query->where('mw.birth_order_id', $birthOrderId);
        }

        return $query
            ->orderBy('mw.event_date')
            ->orderBy('c.identification')
            ->get([
                'mw.id', 'mw.company_id', 'mw.caravan_id', 'c.identification', 'c.sex', 'mw.milestone', 'mw.event_date',
                'mw.weaning_order_id', 'mw.birth_order_id', DB::raw('COALESCE(wo.code, bo.code) as order_code'),
                'c.batch_id', 'b.name as batch_name', 'mw.incident_id', 'i.type as incident_type', 'i.detail as incident_detail',
            ])
            ->map(static fn ($r): array => [
                'id' => (int) $r->id,
                'company_id' => (int) $r->company_id,
                'caravan_id' => (int) $r->caravan_id,
                'identification' => (string) $r->identification,
                'sex' => $r->sex,
                'milestone' => WeighingMilestone::from($r->milestone),
                'event_date' => substr((string) $r->event_date, 0, 10),
                'weaning_order_id' => $r->weaning_order_id !== null ? (int) $r->weaning_order_id : null,
                'birth_order_id' => $r->birth_order_id !== null ? (int) $r->birth_order_id : null,
                'order_code' => $r->order_code,
                'batch_id' => $r->batch_id !== null ? (int) $r->batch_id : null,
                'batch_name' => $r->batch_name,
                'incident_id' => $r->incident_id !== null ? (int) $r->incident_id : null,
                'incident_type' => $r->incident_type,
                'incident_detail' => $r->incident_detail,
            ])
            ->all();
    }

    public function markExpired(array $ids, string $expiredOn, ?int $expiryIncidentId): void
    {
        if ($ids === []) {
            return;
        }

        MilestoneWeighing::withoutGlobalScopes()->whereIn('id', $ids)->update([
            'status' => MilestoneWeighingStatus::EXPIRED->value,
            'stage' => MilestoneWeighingStage::EXPIRED->value,
            'expired_on' => substr($expiredOn, 0, 10),
            'expiry_incident_id' => $expiryIncidentId,
        ]);
    }

    public function createIncident(
        int $companyId,
        WeighingMilestone $milestone,
        MilestoneWeighingIncidentType $type,
        string $detail,
        ?int $weaningOrderId,
        ?int $birthOrderId,
        ?int $raisedByUserId,
    ): int {
        return (int) MilestoneWeighingIncident::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'milestone' => $milestone->value,
            'weaning_order_id' => $weaningOrderId,
            'birth_order_id' => $birthOrderId,
            'type' => $type->value,
            'detail' => $detail,
            'status' => 'OPEN',
            'raised_by_user_id' => $raisedByUserId,
        ])->id;
    }

    public function attachIncident(int $incidentId, WeighingMilestone $milestone, array $caravanIds): void
    {
        if ($caravanIds === []) {
            return;
        }

        MilestoneWeighing::withoutGlobalScopes()
            ->where('milestone', $milestone->value)
            ->whereIn('caravan_id', $caravanIds)
            ->update(['incident_id' => $incidentId]);
    }

    public function settleIncident(int $incidentId): void
    {
        $incident = MilestoneWeighingIncident::withoutGlobalScopes()->find($incidentId);
        if ($incident === null || $incident->status !== 'OPEN' || $incident->type === MilestoneWeighingIncidentType::EXPIRED->value) {
            return;
        }

        $byStatus = MilestoneWeighing::withoutGlobalScopes()
            ->where('incident_id', $incidentId)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        if ((int) ($byStatus[MilestoneWeighingStatus::PENDING->value] ?? 0) > 0) {
            return;
        }

        $weighed = (int) ($byStatus[MilestoneWeighingStatus::WEIGHED->value] ?? 0);
        $expired = (int) ($byStatus[MilestoneWeighingStatus::EXPIRED->value] ?? 0);

        $incident->update([
            'status' => 'RESOLVED',
            'resolution' => match (true) {
                $expired > 0 => "Se pesaron {$weighed}; {$expired} " . ($expired === 1 ? 'quedó' : 'quedaron') . ' sin pesar a tiempo.',
                $weighed === 1 => 'Se pesó la cría.',
                default => "Se pesaron las {$weighed} crías.",
            },
            'resolved_at' => now(),
        ]);
    }

    public function resolveIncident(int $id, int $companyId, string $resolution, ?int $userId): bool
    {
        return MilestoneWeighingIncident::withoutGlobalScopes()
            ->whereKey($id)
            ->where('company_id', $companyId)
            ->where('status', 'OPEN')
            ->update([
                'status' => 'RESOLVED',
                'resolution' => $resolution,
                'resolved_by_user_id' => $userId,
                'resolved_at' => now(),
            ]) === 1;
    }

    public function incidents(int $companyId, ?string $status = null, ?int $weaningOrderId = null, ?int $birthOrderId = null): array
    {
        $pending = DB::table('milestone_weighings')
            ->selectRaw('incident_id, COUNT(*) as total')
            ->where('status', MilestoneWeighingStatus::PENDING->value)
            ->whereNotNull('incident_id')
            ->groupBy('incident_id');

        $query = DB::table('milestone_weighing_incidents as i')
            ->leftJoin('weaning_orders as wo', 'wo.id', '=', 'i.weaning_order_id')
            ->leftJoin('birth_orders as bo', 'bo.id', '=', 'i.birth_order_id')
            ->leftJoinSub($pending, 'p', 'p.incident_id', '=', 'i.id')
            ->where('i.company_id', $companyId);

        if ($status !== null) {
            $query->where('i.status', $status);
        }
        if ($weaningOrderId !== null) {
            $query->where('i.weaning_order_id', $weaningOrderId);
        }
        if ($birthOrderId !== null) {
            $query->where('i.birth_order_id', $birthOrderId);
        }

        return $query
            ->orderByDesc('i.id')
            ->get(['i.*', DB::raw('COALESCE(wo.code, bo.code) as order_code'), DB::raw('COALESCE(p.total, 0) as pending_count')])
            ->map(static fn ($r): array => [
                'id' => (int) $r->id,
                'milestone' => (string) $r->milestone,
                'type' => (string) $r->type,
                'type_label' => MilestoneWeighingIncidentType::from($r->type)->label(),
                'detail' => (string) $r->detail,
                'status' => (string) $r->status,
                'resolution' => $r->resolution,
                'order_code' => $r->order_code,
                'weaning_order_id' => $r->weaning_order_id !== null ? (int) $r->weaning_order_id : null,
                'birth_order_id' => $r->birth_order_id !== null ? (int) $r->birth_order_id : null,
                'pending_count' => (int) $r->pending_count,
                'created_at' => (string) $r->created_at,
                'resolved_at' => $r->resolved_at,
            ])
            ->all();
    }
}
