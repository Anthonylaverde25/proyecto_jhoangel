<?php

declare(strict_types=1);

namespace App\Application\UseCases\Task;

use App\Application\DTOs\Task\CreateTaskDTO;
use App\Core\Access\TaskAccessPolicy;
use App\Core\Entities\TaskEntity;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ITaskRepository;

/**
 * Records a task in the active company, enforcing role/assignee authorization.
 * Same path for the web, the assistant and MCP clients.
 */
final class CreateTaskUseCase
{
    public function __construct(
        private readonly ITaskRepository $tasks,
        private readonly IAccessControl $access,
    ) {
    }

    public function __invoke(CreateTaskDTO $dto): TaskEntity
    {
        $policy = TaskAccessPolicy::resolve($this->access, $dto->actorUserId, $dto->companyId);
        $policy->assertCanCreate($dto->employeeId);

        return $this->tasks->create(
            TaskEntity::create($dto->companyId, trim($dto->description), $dto->urgency, $dto->employeeId, $dto->scheduledFor),
            array_values(array_unique($dto->providerIds)),
        );
    }
}
