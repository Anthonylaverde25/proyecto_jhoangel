<?php

declare(strict_types=1);

namespace App\Application\UseCases\Members;

use App\Application\Services\Members\MemberGuard;
use App\Core\Exceptions\MembershipDomainException;
use App\Core\Interfaces\IUserInvitationRepository;

/** Cancels a pending member invitation: its link stops working (it expires, it is not deleted). */
final class RevokeMemberInvitationUseCase
{
    public function __construct(
        private readonly MemberGuard $guard,
        private readonly IUserInvitationRepository $invitations,
    ) {
    }

    public function __invoke(int $invitationId): void
    {
        $actor = $this->guard->actor();

        if (!$this->invitations->revokeMember($invitationId, $actor->companyId)) {
            throw new MembershipDomainException('Esa invitación ya no está pendiente.');
        }
    }
}
