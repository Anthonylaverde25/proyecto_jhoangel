<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence;

use App\Core\Enums\ServiceOrderIncidentStatus;
use App\Core\Enums\ServiceOrderIncidentType;
use App\Core\Interfaces\IServiceOrderIncidentRepository;
use App\Models\ServiceOrderIncident;

class EloquentServiceOrderIncidentRepository implements IServiceOrderIncidentRepository
{
    public function raise(
        int $companyId,
        ?int $serviceOrderId,
        ?int $femaleCaravanId,
        ServiceOrderIncidentType $type,
        string $detail,
        array $metadata,
        ?int $raisedByUserId,
        ?int $paddockId = null
    ): int {
        $incident = ServiceOrderIncident::withoutGlobalScopes()->create([
            'company_id' => $companyId,
            'service_order_id' => $serviceOrderId,
            'paddock_id' => $paddockId,
            'female_caravan_id' => $femaleCaravanId,
            'type' => $type->value,
            'detail' => $detail,
            'metadata' => $metadata,
            'status' => ServiceOrderIncidentStatus::OPEN->value,
            'raised_by_user_id' => $raisedByUserId,
        ]);

        return (int) $incident->id;
    }

    public function find(int $incidentId, int $companyId): ?array
    {
        $incident = ServiceOrderIncident::withoutGlobalScopes()
            ->where('id', $incidentId)
            ->where('company_id', $companyId)
            ->first(['id', 'service_order_id', 'paddock_id', 'female_caravan_id', 'type', 'status', 'metadata']);

        if ($incident === null) {
            return null;
        }

        return [
            'id' => (int) $incident->id,
            'service_order_id' => $incident->service_order_id !== null ? (int) $incident->service_order_id : null,
            'paddock_id' => $incident->paddock_id !== null ? (int) $incident->paddock_id : null,
            'female_caravan_id' => $incident->female_caravan_id !== null ? (int) $incident->female_caravan_id : null,
            'type' => (string) $incident->type,
            'status' => (string) $incident->status,
            'metadata' => $incident->metadata ?? [],
        ];
    }

    public function openForOrder(int $serviceOrderId, ServiceOrderIncidentType $type, ?int $otherOrderId = null): ?int
    {
        $id = ServiceOrderIncident::withoutGlobalScopes()
            ->where('service_order_id', $serviceOrderId)
            ->where('type', $type->value)
            ->where('status', ServiceOrderIncidentStatus::OPEN->value)
            ->when($otherOrderId !== null, static fn ($q) => $q->where('metadata->other_order_id', $otherOrderId))
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function openOfType(int $companyId, ServiceOrderIncidentType $type, ?int $paddockId = null): array
    {
        return ServiceOrderIncident::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->when($paddockId !== null, static fn ($q) => $q->where('paddock_id', $paddockId))
            ->where('type', $type->value)
            ->where('status', ServiceOrderIncidentStatus::OPEN->value)
            ->orderBy('id')
            ->get(['id', 'service_order_id', 'paddock_id', 'metadata'])
            ->map(static fn (ServiceOrderIncident $i): array => [
                'id' => (int) $i->id,
                'service_order_id' => $i->service_order_id !== null ? (int) $i->service_order_id : null,
                'paddock_id' => $i->paddock_id !== null ? (int) $i->paddock_id : null,
                'metadata' => $i->metadata ?? [],
            ])
            ->all();
    }

    public function openInPaddock(int $companyId, int $paddockId, ServiceOrderIncidentType $type): ?int
    {
        $id = ServiceOrderIncident::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('paddock_id', $paddockId)
            ->where('type', $type->value)
            ->where('status', ServiceOrderIncidentStatus::OPEN->value)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }

    public function attachToOrder(int $incidentId, int $serviceOrderId): void
    {
        ServiceOrderIncident::withoutGlobalScopes()->where('id', $incidentId)->update(['service_order_id' => $serviceOrderId]);
    }

    public function listWithoutOrder(int $companyId, ?int $paddockId, bool $openOnly): array
    {
        return ServiceOrderIncident::withoutGlobalScopes()
            ->with(['femaleCaravan:id,identification', 'paddock:id,name'])
            ->where('company_id', $companyId)
            ->whereNull('service_order_id')
            ->when($paddockId !== null, static fn ($q) => $q->where('paddock_id', $paddockId))
            ->when($openOnly, static fn ($q) => $q->where('status', ServiceOrderIncidentStatus::OPEN->value))
            ->orderByDesc('id')
            ->get()
            ->map(fn (ServiceOrderIncident $incident): array => $this->row($incident))
            ->all();
    }

    public function resolve(int $incidentId, string $resolution, ?int $userId): void
    {
        ServiceOrderIncident::withoutGlobalScopes()
            ->where('id', $incidentId)
            ->update([
                'status' => ServiceOrderIncidentStatus::RESOLVED->value,
                'resolution' => $resolution,
                'resolved_by_user_id' => $userId,
                'resolved_at' => now(),
            ]);
    }

    public function annotate(int $incidentId, array $extra): void
    {
        $incident = ServiceOrderIncident::withoutGlobalScopes()->find($incidentId);
        if ($incident === null) {
            return;
        }
        $current = is_array($incident->metadata) ? $incident->metadata : (json_decode((string) $incident->metadata, true) ?: []);
        $incident->metadata = [...$current, ...$extra];
        $incident->save();
    }

    public function listByOrder(int $serviceOrderId): array
    {
        return ServiceOrderIncident::withoutGlobalScopes()
            ->with(['femaleCaravan:id,identification', 'paddock:id,name'])
            ->where('service_order_id', $serviceOrderId)
            ->orderByDesc('id')
            ->get()
            ->map(fn (ServiceOrderIncident $incident): array => $this->row($incident))
            ->all();
    }

    /** @return array<string, mixed> */
    private function row(ServiceOrderIncident $incident): array
    {
        $type = ServiceOrderIncidentType::tryFrom((string) $incident->type);
        $status = ServiceOrderIncidentStatus::tryFrom((string) $incident->status);
        $open = $status === ServiceOrderIncidentStatus::OPEN;

        return [
            'id' => (int) $incident->id,
            'service_order_id' => $incident->service_order_id,
            'type' => (string) $incident->type,
            'type_label' => $type?->label() ?? (string) $incident->type,
            'female_caravan_id' => $incident->female_caravan_id,
            'female_identification' => $incident->femaleCaravan?->identification,
            'paddock' => $incident->paddock_id !== null ? ['id' => (int) $incident->paddock_id, 'name' => $incident->paddock?->name] : null,
            'detail' => (string) $incident->detail,
            'metadata' => $incident->metadata ?? [],
            'status' => (string) $incident->status,
            'status_label' => $status?->label() ?? (string) $incident->status,
            // Actions only while open: a resolved incident is a record.
            'actions' => $open ? ($type?->actions() ?? []) : [],
            'resolution' => $incident->resolution,
            'resolved_at' => $incident->resolved_at?->format('Y-m-d H:i:s'),
            'created_at' => $incident->created_at?->format('Y-m-d H:i:s'),
        ];
    }
}
