<?php

declare(strict_types=1);

namespace App\Core\Access;

use App\Core\Entities\TaskEntity;
use App\Core\Enums\SystemRole;
use App\Core\Exceptions\AccessDeniedException;
use App\Core\Interfaces\IAccessControl;

/**
 * Pure authorization policy for company tasks:
 * - OWNER and ADMIN manage all tasks (create for anyone, edit, complete/reopen, delete).
 * - FOREMAN can create tasks assigned only to themselves, and complete/reopen only tasks assigned to them.
 * - VETERINARIAN (external) cannot create, edit, complete, or delete internal tasks.
 */
final class TaskAccessPolicy
{
    public function __construct(
        private readonly SystemRole $role,
        private readonly ?int $actorEmployeeId,
    ) {
    }

    public static function resolve(IAccessControl $access, int $userId, int $companyId): self
    {
        $role = $access->roleOf($userId, $companyId);
        if ($role === null) {
            throw AccessDeniedException::missing([], 'No tenés acceso a esta empresa.');
        }

        return new self($role, $access->employeeIdOf($userId, $companyId));
    }

    public function canManageAll(): bool
    {
        return $this->role === SystemRole::OWNER || $this->role === SystemRole::ADMIN;
    }

    public function assertCanCreate(?int $targetEmployeeId): void
    {
        if ($this->canManageAll()) {
            return;
        }

        if ($this->role === SystemRole::FOREMAN) {
            if ($this->actorEmployeeId !== null && $targetEmployeeId === $this->actorEmployeeId) {
                return;
            }

            throw AccessDeniedException::missing(
                [],
                'Como encargado solo podés crear tareas asignadas a vos mismo.'
            );
        }

        throw AccessDeniedException::missing([], 'No tenés permiso para crear tareas.');
    }

    public function assertCanUpdate(TaskEntity $task, bool $changesStatus, bool $changesOtherFields): void
    {
        if ($this->canManageAll()) {
            return;
        }

        if ($this->role === SystemRole::FOREMAN) {
            if ($changesOtherFields) {
                throw AccessDeniedException::missing(
                    [],
                    'Solo un dueño o administrador puede editar los datos de una tarea.'
                );
            }

            if ($changesStatus) {
                if ($this->actorEmployeeId !== null && $task->getAssignee()?->id === $this->actorEmployeeId) {
                    return;
                }

                throw AccessDeniedException::missing(
                    [],
                    'Solo el responsable asignado o un administrador puede completar o reabrir esta tarea.'
                );
            }

            return;
        }

        throw AccessDeniedException::missing([], 'No tenés permiso para modificar tareas.');
    }

    public function assertCanDelete(TaskEntity $task): void
    {
        if ($this->canManageAll()) {
            return;
        }

        throw AccessDeniedException::missing([], 'Solo un dueño o administrador puede eliminar tareas.');
    }
}
