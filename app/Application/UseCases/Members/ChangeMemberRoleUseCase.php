<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Application\Services\Members\MemberGuard;
use App\Core\Access\MembershipRules;
use App\Core\Entities\MembershipEntity;
use App\Core\Enums\SystemRole;
use App\Core\Interfaces\IMembershipRepository;

/** Changes a member's role, within the actor's rank. */
final class ChangeMemberRoleUseCase
{
    public function __construct(
        private readonly MemberGuard $guard,
        private readonly IMembershipRepository $memberships,
    ) {
    }

    public function __invoke(int $membershipId, SystemRole $role): MembershipEntity
    {
        $actor = $this->guard->actor();
        $this->guard->target($membershipId, $actor);
        MembershipRules::assertCanAssign($actor->role, $role);

        $this->memberships->changeRole($membershipId, $role);

        return $this->memberships->find($membershipId, $actor->companyId);
    }
}
