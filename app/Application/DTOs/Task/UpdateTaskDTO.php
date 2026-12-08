<?php

declare(strict_types=1);

namespace App\Application\DTOs\Task;

use App\Core\Enums\TaskStatus;
use App\Core\Enums\TaskUrgency;

/**
 * A partial edit: null keeps the current value. An empty provider list removes every provider.
 * The assignee and the day change only when their flag is set; then null clears them.
 */
final class UpdateTaskDTO
{
    /**
     * @param list<int>|null $providerIds
     */
    public function __construct(
        public readonly int $taskId,
        public readonly int $companyId,
        public readonly ?string $description = null,
        public readonly ?TaskUrgency $urgency = null,
        public readonly ?array $providerIds = null,
        public readonly bool $changesAssignee = false,
        public readonly ?int $employeeId = null,
        public readonly bool $changesSchedule = false,
        public readonly ?\DateTimeImmutable $scheduledFor = null,
        public readonly ?TaskStatus $status = null,
        public readonly int $actorUserId = 0,
    ) {
    }
}
