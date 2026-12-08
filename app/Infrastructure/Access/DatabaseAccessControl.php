<?php

declare(strict_types=1);

namespace App\Infrastructure\Access;

use App\Core\Access\PermissionSet;
use App\Core\Enums\SystemRole;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ICompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Effective permissions = role (permission_role) ∪ single grants in force
 * (company_user_permissions). A grant is in force while it is not revoked, has started and has
 * not expired; nothing cleans expired rows, the check simply ignores them.
 */
final class DatabaseAccessControl implements IAccessControl
{
    public function __construct(private readonly ICompanyContext $companyContext)
    {
    }

    public function current(): PermissionSet
    {
        $user = auth('sanctum')->user();
        $companyId = $this->companyContext->getCompanyId();

        if ($user === null || $companyId === null) {
            return PermissionSet::empty();
        }

        return $this->permissionsFor((int) $user->getAuthIdentifier(), $companyId);
    }

    public function can(string ...$codes): bool
    {
        return $this->current()->hasAny(...$codes);
    }

    public function permissionsFor(int $userId, int $companyId): PermissionSet
    {
        $membership = DB::table('company_user')
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->first(['id', 'role_id']);

        if ($membership === null) {
            return PermissionSet::empty();
        }

        $fromRole = DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permission_role.role_id', $membership->role_id)
            ->pluck('permissions.code');

        $now = now();
        $granted = DB::table('company_user_permissions')
            ->join('permissions', 'permissions.id', '=', 'company_user_permissions.permission_id')
            ->where('company_user_permissions.company_user_id', $membership->id)
            ->whereNull('company_user_permissions.revoked_at')
            ->where('company_user_permissions.starts_at', '<=', $now)
            ->where(fn ($query) => $query
                ->whereNull('company_user_permissions.expires_at')
                ->orWhere('company_user_permissions.expires_at', '>', $now))
            ->pluck('permissions.code');

        return new PermissionSet([...$fromRole->all(), ...$granted->all()]);
    }

    public function roleOf(int $userId, int $companyId): ?SystemRole
    {
        $code = DB::table('company_user')
            ->join('roles', 'roles.id', '=', 'company_user.role_id')
            ->where('company_user.user_id', $userId)
            ->where('company_user.company_id', $companyId)
            ->value('roles.code');

        return $code === null ? null : SystemRole::tryFrom((string) $code);
    }

    public function employeeIdOf(int $userId, int $companyId): ?int
    {
        $employeeId = DB::table('company_user')
            ->where('user_id', $userId)
            ->where('company_id', $companyId)
            ->value('employee_id');

        return $employeeId === null ? null : (int) $employeeId;
    }
}
