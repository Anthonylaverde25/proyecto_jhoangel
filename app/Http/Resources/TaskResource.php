<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Core\Entities\TaskEntity;
use App\Core\ValueObjects\TaskProviderRef;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TaskEntity
 */
class TaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var TaskEntity $this */
        return [
            'id' => $this->getId(),
            'description' => $this->getDescription(),
            'urgency' => $this->getUrgency()->value,
            'status' => $this->getStatus()->value,
            'providers' => array_map(
                static fn (TaskProviderRef $provider): array => ['id' => $provider->id, 'name' => $provider->name],
                $this->getProviders()
            ),
            'assignee' => $this->getAssignee() !== null
                ? ['id' => $this->getAssignee()->id, 'name' => $this->getAssignee()->name]
                : null,
            'scheduled_for' => $this->getScheduledFor()?->format('Y-m-d'),
            'completed_at' => $this->getCompletedAt()?->format(DATE_ATOM),
            'notified_employee' => $this->getNotifiedEmployee() !== null
                ? ['id' => $this->getNotifiedEmployee()->id, 'name' => $this->getNotifiedEmployee()->name]
                : null,
            'notified_at' => $this->getNotifiedAt()?->format(DATE_ATOM),
            'created_at' => $this->getCreatedAt()?->format(DATE_ATOM),
            'updated_at' => $this->getUpdatedAt()?->format(DATE_ATOM),
        ];
    }
}
