<?php

declare(strict_types=1);

namespace App\Application\UseCases\Task;

use App\Application\DTOs\Task\UpdateTaskDTO;
use App\Core\Access\TaskAccessPolicy;
use App\Core\Entities\TaskEntity;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ITaskRepository;

/**
 * Edits the text, urgency, status, providers, assignee and/or day of a task of the active company,
 * enforcing role and assignee ownership rules across web and AI channels.
 */
final class UpdateTaskUseCase
{
    public function __construct(
        private readonly ITaskRepository $tasks,
        private readonly IAccessControl $access,
    ) {
    }

    /** @return TaskEntity|null null when the task does not exist in the company */
    public function __invoke(UpdateTaskDTO $dto): ?TaskEntity
    {
        $task = $this->tasks->findForCompany($dto->taskId, $dto->companyId);
        if ($task === null) {
            return null;
        }

        $policy = TaskAccessPolicy::resolve($this->access, $dto->actorUserId, $dto->companyId);
        $changesStatus = $dto->status !== null;
        $changesOtherFields = $dto->description !== null
            || $dto->urgency !== null
            || $dto->providerIds !== null
            || $dto->changesAssignee
            || $dto->changesSchedule;

        $policy->assertCanUpdate($task, $changesStatus, $changesOtherFields);

        $task = $task->withChanges($dto->description !== null ? trim($dto->description) : null, $dto->urgency);
        if ($dto->status !== null) {
            $task = $task->withStatus($dto->status);
        }
        if ($dto->changesAssignee) {
            $task = $task->withAssignee($dto->employeeId);
        }
        if ($dto->changesSchedule) {
            $task = $task->withSchedule($dto->scheduledFor);
        }

        return $this->tasks->update(
            $task,
            $dto->providerIds !== null ? array_values(array_unique($dto->providerIds)) : null,
        );
    }
}
