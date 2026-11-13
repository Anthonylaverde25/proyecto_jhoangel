<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Core\Access\PermissionSet;
use App\Core\Enums\SystemRole;
use App\Core\Exceptions\AccessDeniedException;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ICompanyContext;

/** Who is managing the members right now: their id, company, role and effective permissions. */
final readonly class MemberActor
{
    public function __construct(
        public int $userId,
        public int $companyId,
        public SystemRole $role,
        public PermissionSet $permissions,
    ) {
    }

    public static function resolve(IAccessControl $access, ICompanyContext $context): self
    {
        $user = auth('sanctum')->user();
        $companyId = $context->getCompanyId();
        $role = $user !== null && $companyId !== null ? $access->roleOf((int) $user->getAuthIdentifier(), $companyId) : null;

        if ($user === null || $companyId === null || $role === null) {
            throw AccessDeniedException::missing([], 'No tenés acceso a esta empresa.');
        }

        return new self(
            (int) $user->getAuthIdentifier(),
            $companyId,
            $role,
            $access->permissionsFor((int) $user->getAuthIdentifier(), $companyId),
        );
    }
}
