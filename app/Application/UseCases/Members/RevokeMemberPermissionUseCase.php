<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Application\Services\Members\MemberGuard;
use App\Core\Entities\MembershipEntity;
use App\Core\Exceptions\MembershipDomainException;
use App\Core\Interfaces\IMembershipRepository;

/** Ends a single permission now. The row stays, with who revoked it and when. */
final class RevokeMemberPermissionUseCase
{
    public function __construct(
        private readonly MemberGuard $guard,
        private readonly IMembershipRepository $memberships,
    ) {
    }

    public function __invoke(int $membershipId, int $grantId): MembershipEntity
    {
        $actor = $this->guard->actor();
        $this->guard->target($membershipId, $actor);

        if (!$this->memberships->revokeGrant($membershipId, $grantId, $actor->userId)) {
            throw new MembershipDomainException('Ese permiso ya no está vigente.');
        }

        return $this->memberships->find($membershipId, $actor->companyId);
    }
}
