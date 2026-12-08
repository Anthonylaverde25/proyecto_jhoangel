<?php

declare(strict_types=1);

namespace App\Application\Mappers;

use App\Core\Entities\TaskEntity;
use App\Core\Enums\TaskStatus;
use App\Core\Enums\TaskUrgency;
use App\Core\ValueObjects\TaskAssigneeRef;
use App\Core\ValueObjects\TaskProviderRef;
use App\Models\Partner;
use App\Models\Task;
use DateTimeImmutable;

final class TaskMapper
{
    public static function toDomain(Task $model): TaskEntity
    {
        $providers = $model->relationLoaded('providers')
            ? $model->providers
                ->map(fn (Partner $provider): TaskProviderRef => new TaskProviderRef((int) $provider->id, (string) $provider->name))
                ->values()
                ->all()
            : [];

        return new TaskEntity(
            id: (int) $model->id,
            companyId: (int) $model->company_id,
            description: (string) $model->description,
            urgency: TaskUrgency::tryFrom((string) $model->urgency) ?? TaskUrgency::default(),
            providers: $providers,
            assignee: $model->employee_id !== null
                ? new TaskAssigneeRef((int) $model->employee_id, (string) $model->employee?->fullName())
                : null,
            scheduledFor: $model->scheduled_for ? new DateTimeImmutable((string) $model->scheduled_for) : null,
            createdAt: $model->created_at ? new DateTimeImmutable((string) $model->created_at) : null,
            updatedAt: $model->updated_at ? new DateTimeImmutable((string) $model->updated_at) : null,
            status: TaskStatus::tryFrom((string) $model->status) ?? TaskStatus::default(),
            completedAt: $model->completed_at ? new DateTimeImmutable((string) $model->completed_at) : null,
            notifiedEmployee: $model->notified_employee_id !== null
                ? new TaskAssigneeRef((int) $model->notified_employee_id, (string) $model->notifiedEmployee?->fullName())
                : null,
            notifiedAt: $model->notified_at ? new DateTimeImmutable((string) $model->notified_at) : null,
        );
    }
}
