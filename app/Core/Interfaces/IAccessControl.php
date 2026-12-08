<?php

declare(strict_types=1);

namespace App\Core\Interfaces;

use App\Core\Access\PermissionSet;
use App\Core\Enums\SystemRole;

/**
 * What a member may do in a company: the permissions of their role plus the single permissions
 * granted to them and still in force. The API is the authority; the SPA only mirrors it.
 */
interface IAccessControl
{
    /** Effective permissions of the authenticated user in the active company (empty without either). */
    public function current(): PermissionSet;

    /** Any of the codes, for the authenticated user in the active company. */
    public function can(string ...$codes): bool;

    public function permissionsFor(int $userId, int $companyId): PermissionSet;

    public function roleOf(int $userId, int $companyId): ?SystemRole;

    /** Linked employee id of the member in the company, or null when unlinked / external. */
    public function employeeIdOf(int $userId, int $companyId): ?int;
}
