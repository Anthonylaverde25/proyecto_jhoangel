<?php

declare(strict_types=1);

namespace App\Application\UseCases\Task;

use App\Core\Access\TaskAccessPolicy;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ITaskRepository;

/**
 * Permanently removes a task of the active company (OWNER / ADMIN only, web UI only).
 */
final class DeleteTaskUseCase
{
    public function __construct(
        private readonly ITaskRepository $tasks,
        private readonly IAccessControl $access,
    ) {
    }

    public function __invoke(int $taskId, int $companyId, int $actorUserId): bool
    {
        $task = $this->tasks->findForCompany($taskId, $companyId);
        if ($task === null) {
            return false;
        }

        $policy = TaskAccessPolicy::resolve($this->access, $actorUserId, $companyId);
        $policy->assertCanDelete($task);

        return $this->tasks->deleteForCompany($taskId, $companyId);
    }
}
