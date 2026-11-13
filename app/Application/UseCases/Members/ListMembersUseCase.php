<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Application\Services\Members\MemberGuard;
use App\Core\Entities\MembershipEntity;
use App\Core\Entities\UserInvitationEntity;
use App\Core\Interfaces\IMembershipRepository;
use App\Core\Interfaces\IUserInvitationRepository;

/** The members of the active company with their single grants, and the invitations still pending. */
final class ListMembersUseCase
{
    public function __construct(
        private readonly MemberGuard $guard,
        private readonly IMembershipRepository $memberships,
        private readonly IUserInvitationRepository $invitations,
    ) {
    }

    /** @return array{actor: MemberActor, members: list<MembershipEntity>, invitations: list<UserInvitationEntity>} */
    public function __invoke(): array
    {
        $actor = $this->guard->actor();

        return [
            'actor' => $actor,
            'members' => $this->memberships->listForCompany($actor->companyId),
            'invitations' => $this->invitations->pendingMembers($actor->companyId),
        ];
    }
}
