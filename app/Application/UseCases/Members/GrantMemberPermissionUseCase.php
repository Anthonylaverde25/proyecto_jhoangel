<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Application\Services\Members\MemberGuard;
use App\Core\Access\MembershipRules;
use App\Core\Entities\MembershipEntity;
use App\Core\Exceptions\MembershipDomainException;
use App\Core\Interfaces\IAccessControl;
use App\Core\Interfaces\IMembershipRepository;
use DateTimeImmutable;

/** A single permission on top of the member's role, with a reason and an optional expiry. */
final class GrantMemberPermissionUseCase
{
    public function __construct(
        private readonly MemberGuard $guard,
        private readonly IMembershipRepository $memberships,
        private readonly IAccessControl $access,
    ) {
    }

    public function __invoke(int $membershipId, string $code, ?string $reason, ?DateTimeImmutable $expiresAt): MembershipEntity
    {
        $actor = $this->guard->actor();
        $target = $this->guard->target($membershipId, $actor);
        MembershipRules::assertCanGrant($actor->permissions, $code);

        if ($expiresAt !== null && $expiresAt <= new DateTimeImmutable()) {
            throw new MembershipDomainException('El vencimiento tiene que ser una fecha futura.');
        }

        if ($this->access->permissionsFor($target->getUserId(), $actor->companyId)->has($code)) {
            throw new MembershipDomainException('Ya tiene ese permiso, por su rol o por un permiso suelto vigente.');
        }

        $reason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;
        $this->memberships->grant($membershipId, $code, $reason, $expiresAt, $actor->userId);

        return $this->memberships->find($membershipId, $actor->companyId);
    }
}
