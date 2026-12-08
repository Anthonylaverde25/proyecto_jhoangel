<?php

declare(strict_types=1);

namespace App\Application\UseCases\Task;

use App\Core\Access\TaskAccessPolicy;
use App\Core\Entities\TaskEntity;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\IEmployeeRepository;
use App\Core\Interfaces\ITaskRepository;
use DomainException;

/**
 * Records that a pending task was communicated via WhatsApp to a company employee.
 * Restricted to OWNER and ADMIN.
 */
final class RecordTaskWhatsAppNotificationUseCase
{
    public function __construct(
        private readonly ITaskRepository $tasks,
        private readonly IAccessControl $access,
        private readonly IEmployeeRepository $employees,
    ) {
    }

    /**
     * @throws DomainException
     */
    public function __invoke(int $taskId, int $companyId, int $actorUserId, int $employeeId): ?TaskEntity
    {
        $policy = TaskAccessPolicy::resolve($this->access, $actorUserId, $companyId);
        $policy->assertCanNotifyWhatsApp();

        $task = $this->tasks->findForCompany($taskId, $companyId);
        if ($task === null) {
            return null;
        }

        if (!$task->canShareWhatsApp()) {
            throw new DomainException('Solo se pueden notificar por WhatsApp las tareas pendientes.');
        }

        $employee = $this->employees->findForCompany($employeeId, $companyId);
        if ($employee === null) {
            throw new DomainException('El empleado seleccionado no pertenece a esta empresa.');
        }

        return $this->tasks->update($task->withWhatsAppNotification($employeeId), null);
    }
}
