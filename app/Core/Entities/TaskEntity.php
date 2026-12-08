<?php

declare(strict_types=1);

namespace App\Core\Entities;

use App\Core\Enums\TaskStatus;
use App\Core\Enums\TaskUrgency;
use App\Core\ValueObjects\TaskAssigneeRef;
use App\Core\ValueObjects\TaskProviderRef;
use DateTimeImmutable;

/**
 * A to-do of a company: its text, urgency, lifecycle status (pending or completed),
 * providers it concerns and, optionally, the employee and day it is scheduled for.
 */
final class TaskEntity
{
    public const MAX_DESCRIPTION_LENGTH = 2000;
    public const MAX_PROVIDERS = 20;

    /**
     * @param list<TaskProviderRef> $providers
     */
    public function __construct(
        private readonly ?int $id,
        private readonly int $companyId,
        private readonly string $description,
        private readonly TaskUrgency $urgency = TaskUrgency::NOT_URGENT,
        private readonly array $providers = [],
        private readonly ?TaskAssigneeRef $assignee = null,
        private readonly ?DateTimeImmutable $scheduledFor = null,
        private readonly ?DateTimeImmutable $createdAt = null,
        private readonly ?DateTimeImmutable $updatedAt = null,
        private readonly TaskStatus $status = TaskStatus::PENDING,
        private readonly ?DateTimeImmutable $completedAt = null,
        private readonly ?TaskAssigneeRef $notifiedEmployee = null,
        private readonly ?DateTimeImmutable $notifiedAt = null,
    ) {
    }

    public static function create(
        int $companyId,
        string $description,
        TaskUrgency $urgency,
        ?int $employeeId = null,
        ?DateTimeImmutable $scheduledFor = null,
    ): self {
        return new self(
            id: null,
            companyId: $companyId,
            description: $description,
            urgency: $urgency,
            providers: [],
            assignee: $employeeId !== null ? new TaskAssigneeRef($employeeId, '') : null,
            scheduledFor: $scheduledFor,
            status: TaskStatus::PENDING,
            completedAt: null,
        );
    }

    /** The same task with a new text and/or urgency; null keeps the current value. */
    public function withChanges(?string $description, ?TaskUrgency $urgency): self
    {
        return new self(
            $this->id,
            $this->companyId,
            $description ?? $this->description,
            $urgency ?? $this->urgency,
            $this->providers,
            $this->assignee,
            $this->scheduledFor,
            $this->createdAt,
            $this->updatedAt,
            $this->status,
            $this->completedAt,
            $this->notifiedEmployee,
            $this->notifiedAt,
        );
    }

    /** Transitions between pending and completed, setting or clearing completedAt. */
    public function withStatus(TaskStatus $status, ?DateTimeImmutable $now = null): self
    {
        if ($status === $this->status) {
            return $this;
        }

        $completedAt = $status === TaskStatus::COMPLETED
            ? ($now ?? new DateTimeImmutable())
            : null;

        return new self(
            $this->id,
            $this->companyId,
            $this->description,
            $this->urgency,
            $this->providers,
            $this->assignee,
            $this->scheduledFor,
            $this->createdAt,
            $this->updatedAt,
            $status,
            $completedAt,
            $this->notifiedEmployee,
            $this->notifiedAt,
        );
    }

    /** The same task scheduled for another employee, or for nobody (null). */
    public function withAssignee(?int $employeeId): self
    {
        return new self(
            $this->id,
            $this->companyId,
            $this->description,
            $this->urgency,
            $this->providers,
            $employeeId !== null ? new TaskAssigneeRef($employeeId, '') : null,
            $this->scheduledFor,
            $this->createdAt,
            $this->updatedAt,
            $this->status,
            $this->completedAt,
            $this->notifiedEmployee,
            $this->notifiedAt,
        );
    }

    /** The same task scheduled for another day, or for none (null). */
    public function withSchedule(?DateTimeImmutable $scheduledFor): self
    {
        return new self(
            $this->id,
            $this->companyId,
            $this->description,
            $this->urgency,
            $this->providers,
            $this->assignee,
            $scheduledFor,
            $this->createdAt,
            $this->updatedAt,
            $this->status,
            $this->completedAt,
            $this->notifiedEmployee,
            $this->notifiedAt,
        );
    }

    /** Records that the task was communicated via WhatsApp to the given employee. */
    public function withWhatsAppNotification(int $employeeId, ?DateTimeImmutable $now = null): self
    {
        return new self(
            $this->id,
            $this->companyId,
            $this->description,
            $this->urgency,
            $this->providers,
            $this->assignee,
            $this->scheduledFor,
            $this->createdAt,
            $this->updatedAt,
            $this->status,
            $this->completedAt,
            new TaskAssigneeRef($employeeId, ''),
            $now ?? new DateTimeImmutable(),
        );
    }

    public function canShareWhatsApp(): bool
    {
        return $this->status === TaskStatus::PENDING;
    }

    public function getNotifiedEmployee(): ?TaskAssigneeRef
    {
        return $this->notifiedEmployee;
    }

    public function getNotifiedAt(): ?DateTimeImmutable
    {
        return $this->notifiedAt;
    }

    public function getAssignee(): ?TaskAssigneeRef
    {
        return $this->assignee;
    }

    public function getScheduledFor(): ?DateTimeImmutable
    {
        return $this->scheduledFor;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCompanyId(): int
    {
        return $this->companyId;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    public function getUrgency(): TaskUrgency
    {
        return $this->urgency;
    }

    public function getStatus(): TaskStatus
    {
        return $this->status;
    }

    public function getCompletedAt(): ?DateTimeImmutable
    {
        return $this->completedAt;
    }

    /** @return list<TaskProviderRef> */
    public function getProviders(): array
    {
        return $this->providers;
    }

    public function getCreatedAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
