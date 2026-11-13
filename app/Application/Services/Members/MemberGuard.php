<?php

declare(strict_types=1);

namespace App\Application\Services\Members;

use App\Application\UseCases\Members\MemberActor;
use App\Core\Access\MembershipRules;
use App\Core\Entities\MembershipEntity;
use App\Core\Exceptions\MembershipDomainException;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\ICompanyContext;
use App\Core\Interfaces\IMembershipRepository;

/** Resolves who acts and the member they act on, applying the rank rules once. */
final class MemberGuard
{
    public function __construct(
        private readonly IMembershipRepository $memberships,
        private readonly IAccessControl $access,
        private readonly ICompanyContext $context,
    ) {
    }

    public function actor(): MemberActor
    {
        return MemberActor::resolve($this->access, $this->context);
    }

    public function target(int $membershipId, MemberActor $actor): MembershipEntity
    {
        $target = $this->memberships->find($membershipId, $actor->companyId)
            ?? throw new MembershipDomainException('Ese miembro no pertenece a la empresa.');

        MembershipRules::assertCanManage($actor->role, $target->getRole(), $target->getUserId() === $actor->userId);

        return $target;
    }
}
